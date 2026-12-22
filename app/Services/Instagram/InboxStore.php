<?php

namespace App\Services\Instagram;

use App\Jobs\RefreshInstagramAvatar;
use App\Models\InstagramAccount;
use App\Models\InstagramContact;
use App\Models\InstagramConversation;
use App\Models\InstagramMessage;
use App\Models\InstagramMessageAttachment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class InboxStore
{
    public function participant(InstagramAccount $a, array $row): array
    {
        $participants = $row['participants']['data'] ?? [];
        if (! is_array($participants) || count($participants) !== 2 || ! empty($row['participants']['paging']['next'])) {
            throw new RuntimeException('invalid_participants');
        }
        $other = array_values(array_filter($participants, fn ($p) => ($p['id'] ?? null) !== $a->instagram_user_id));
        if (count($other) !== 1 || ! is_string($other[0]['id'] ?? null) || ! preg_match('/^[1-9]\d{0,31}$/D', $other[0]['id'] ?? '')) {
            throw new RuntimeException('invalid_participants');
        }

        return $other[0];
    }

    public function time(mixed $value): CarbonImmutable
    {
        if (is_int($value) || is_string($value) && ctype_digit($value)) {
            return CarbonImmutable::createFromTimestampUTC($value);
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $value)) {
            throw new RuntimeException('invalid_timestamp');
        }

        return CarbonImmutable::parse($value, 'UTC')->utc()->startOfSecond();
    }

    public function incoming(InstagramAccount $a, string $peer, #[\SensitiveParameter] array $item): bool
    {
        $from = $item['from']['id'] ?? null;
        $incoming = $from === $peer;
        $to = $item['to']['data'] ?? [];
        if ((! $incoming && $from !== $a->instagram_user_id) || count($to) !== 1 || ($to[0]['id'] ?? null) !== ($incoming ? $a->instagram_user_id : $peer)) {
            throw new RuntimeException('invalid_participants');
        }

        return $incoming;
    }

    // Caller holds the account row lock for this entire conversation snapshot.
    public function save(InstagramAccount $a, array $row, array $profile, #[\SensitiveParameter] array $messages, bool $webhook = false, bool $recovery = false, ?int $liveSince = null): int
    {
        $other = $this->participant($a, $row);
        $identity = ['instagram_account_id' => $a->id, 'instagram_user_id' => $a->instagram_user_id, 'facebook_page_id' => $a->facebook_page_id ?? '', 'participant_id' => $other['id']];
        $contact = InstagramContact::where($identity)->first() ?? new InstagramContact;
        $contact->forceFill($identity + ['synced_at' => $webhook && $contact->exists ? $contact->synced_at : now()]);
        foreach (['name', 'username'] as $key) {
            $value = $profile[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                if (filled($contact->$key)) {
                    continue;
                }
                $value = $other[$key] ?? null;
            }
            if (is_string($value) && trim($value) !== '') {
                $contact->$key = mb_substr($this->safeText($a, trim($value)), 0, 255);
            }
        }
        $avatar = $this->avatarSource($a, $profile);
        if ($avatar !== null) {
            $contact->avatar = $avatar;
        }
        $contact->saveOrFail();
        $id = MessagingClient::identifier($row['id']);
        $hash = hash('sha256', $id);
        $thread = $a->conversations()->where('external_hash', $hash)->first() ?? new InstagramConversation;
        if ($thread->exists && $thread->instagram_contact_id !== $contact->id) {
            throw new RuntimeException('account_changed');
        }
        $updated = $this->time($row['updated_time']);
        $thread->forceFill([
            'scope' => $a->inboxScope(),
            'external_id' => $id,
            'external_hash' => $hash,
            'instagram_contact_id' => $contact->id,
            // A webhook is not a complete provider snapshot. Keep incremental discovery eligible.
            'provider_activity_at' => ($webhook || $recovery) ? ($thread->provider_activity_at ?? $thread->activity_at ?? CarbonImmutable::createFromTimestampUTC(0)) : $updated,
            'activity_at' => $thread->activity_at?->gt($updated) ? $thread->activity_at : $updated,
            'synced_at' => $webhook && $thread->exists ? $thread->synced_at : now(),
        ])->saveOrFail();

        $known = $thread->messages()->with('attachments')
            ->whereIn('external_hash', array_map(fn ($item) => hash('sha256', $item['id']), $messages))
            ->get()->keyBy('external_hash');
        $inserted = 0;
        foreach ($messages as $item) {
            $incoming = $this->incoming($a, $other['id'], $item);
            $key = hash('sha256', $item['id']);
            $message = $known->get($key) ?? new InstagramMessage;
            if ($recovery && $message->exists) {
                if ($message->direction !== ($incoming ? 'incoming' : 'outgoing')) {
                    throw new RuntimeException('invalid_participants');
                }
                if (! $incoming) {
                    InboxReplies::reconcile($message);
                }

                continue;
            }
            if ($recovery) {
                $message->historical = $liveSince === null || $this->time($item['created_time'])->timestamp < $liveSince;
            }
            $message->forceFill([
                'instagram_conversation_id' => $thread->id,
                'external_id' => $item['id'],
                'external_hash' => $key,
                'direction' => $incoming ? 'incoming' : 'outgoing',
                'sent_at' => $this->time($item['created_time']),
                'synced_at' => now(),
            ]);
            if (is_string($item['message'] ?? null) && trim($item['message']) !== '') {
                $message->body = $this->safeText($a, $item['message']);
            }
            $context = $message->context ?? [];
            foreach (['story', 'shares'] as $field) {
                if (! empty($item[$field]) && is_array($item[$field]) && ($field !== 'shares' || ! empty($item[$field]['data']))) {
                    $payload = json_encode($item[$field], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                    if (strlen($payload) <= 65536 && ! $this->sensitive($a, $payload)) {
                        $context[$field] = array_replace_recursive($context[$field] ?? [], array_filter($item[$field], fn ($value) => filled($value)));
                    }
                }
            }
            if (($item['is_unsupported'] ?? false) === true) {
                $context['is_unsupported'] = true;
            }
            $message->context = $context ?: null;
            $message->content_kind = match (true) {
                ! empty($context['story']) => 'story',
                ! empty($context['shares']['data']) => 'share',
                ! empty($item['attachments']['data']) || $message->content_kind === 'attachment' => 'attachment',
                filled($message->body) => 'text',
                isset($context['is_unsupported']) => 'unsupported',
                default => 'unknown',
            };
            $message->saveOrFail();
            if (! $incoming) {
                InboxReplies::reconcile($message);
            }
            if ($webhook && $incoming && $message->wasRecentlyCreated) {
                DB::afterCommit(fn () => RefreshInstagramAvatar::enqueue($a, $thread->id));
            }
            $inserted += (int) $message->wasRecentlyCreated;
            $seen = [];
            foreach ($item['attachments']['data'] ?? [] as $index => $file) {
                $kind = isset($file['image_data']) ? 'image' : (isset($file['video_data']) ? 'video' : 'file');
                $metadata = $file[$kind.'_data'] ?? [];
                $key = hash('sha256', $webhook ? "webhook:$index" : ($file['id'] ?? "slot:$index"));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $asset = $message->wasRecentlyCreated ? null : $message->attachments->firstWhere('external_hash', $key);
                // Webhook files have no Graph attachment ID. Promote the matching slot on first sync.
                if (! $asset && ! $webhook && ! $message->wasRecentlyCreated) {
                    $asset = $message->attachments->firstWhere('external_hash', hash('sha256', "webhook:$index"));
                }
                $asset ??= new InstagramMessageAttachment;
                if ($asset->exists && $kind === 'file' && $asset->kind !== 'file') {
                    continue;
                }
                $asset->forceFill(['instagram_message_id' => $message->id, 'external_hash' => $key, 'kind' => $kind, 'synced_at' => now()]);
                foreach (['width', 'height'] as $field) {
                    if (is_int($metadata[$field] ?? null) && $metadata[$field] > 0 && $metadata[$field] <= 100000) {
                        $asset->$field = $metadata[$field];
                    }
                }
                $source = match ($kind) {
                    'image' => $metadata['url'] ?? $metadata['preview_url'] ?? $file['file_url'] ?? null,
                    'video' => $metadata['url'] ?? $file['file_url'] ?? null,
                    default => null,
                };
                $asset->private_source = $this->privateSource($a, $source) ?? $asset->private_source;
                $asset->saveOrFail();
            }
        }

        if (! $webhook && ! $recovery && $inserted && config('services.instagram.realtime.enabled')) {
            DB::afterCommit(fn () => app(InboxRealtime::class)->notify($a->id, $thread->id, 'summary'));
        }

        return $inserted;
    }

    private function sensitive(InstagramAccount $a, #[\SensitiveParameter] string $text): bool
    {
        $decoded = rawurldecode($text);

        return str_contains(strtolower($decoded), 'access_token') || str_contains($decoded, InstagramCredentials::token($a, 'inbox'));
    }

    public function avatarSource(InstagramAccount $a, #[\SensitiveParameter] array $profile): ?string
    {
        return $this->privateSource($a, $profile['profile_pic'] ?? null);
    }

    private function privateSource(InstagramAccount $a, #[\SensitiveParameter] mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 16384 || ! preg_match('~\Ahttps://[a-z0-9.-]+\.(fbcdn\.net|cdninstagram\.com)/~i', $url)) {
            return null;
        }

        return $this->sensitive($a, $url) ? null : $url;
    }

    private function safeText(InstagramAccount $a, #[\SensitiveParameter] string $text): string
    {
        return preg_replace('~https?://[^\s/]*(?:fbcdn\.net|cdninstagram\.com|graph\.facebook\.com)/\S+~iu', '[private media]', str_replace(InstagramCredentials::token($a, 'inbox'), '[redacted]', $text));
    }
}
