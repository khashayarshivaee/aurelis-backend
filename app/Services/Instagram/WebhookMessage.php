<?php

namespace App\Services\Instagram;

use App\Events\InstagramMessageReceived;
use App\Models\InstagramAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class WebhookMessage
{
    public function __construct(private MessagingClient $client, private InboxStore $store) {}

    public function resolve(InstagramAccount $account, string $peer): array
    {
        $threads = $account->conversations()->whereHas('contact', fn ($q) => $q->where([
            'participant_id' => $peer, 'instagram_account_id' => $account->id,
            'instagram_user_id' => $account->instagram_user_id, 'facebook_page_id' => $account->facebook_page_id ?? '',
        ]))->limit(2)->get();
        if ($threads->count() === 1) {
            return ['id' => $threads->first()->external_id, 'participants' => ['data' => [['id' => $account->instagram_user_id], ['id' => $peer]]]];
        }
        if ($threads->isNotEmpty()) {
            throw new VerificationFailed('ambiguous', 'Multiple local conversations.');
        }

        $generation = $account->inboxGeneration();
        $key = 'inbox:mappings:'.$generation;
        $cached = Cache::get($key);
        if ($cached && ($known = Crypt::decrypt($cached)[$peer] ?? null)) {
            return $this->unique($known);
        }
        if (Cache::has($generation.':cooldown')) {
            throw new VerificationFailed('rate_limited', 'Messaging cooldown.');
        }
        $client = $this->client->bounded(6);
        [$rows, $next] = $client->participantConversation($account, $peer);
        $matches = $this->index($account, $rows);
        if ($next === null && isset($matches[$peer])) {
            return $this->unique($matches[$peer]);
        }

        // A filtered cursor cannot be used on the unfiltered edge. Share only a complete scan.
        $lock = Cache::lock($key.':lock', 35);
        if (! $lock->get()) {
            throw new VerificationFailed('unresolved', 'Lookup in progress.');
        }
        try {
            $encrypted = Cache::get($key);
            if ($encrypted) {
                $index = Crypt::decrypt($encrypted);
            } else {
                $index = $seen = [];
                $cursor = null;
                do {
                    if (count($seen) >= 5 || isset($seen[$cursor])) {
                        throw new VerificationFailed('unresolved', 'Incomplete conversation scan.');
                    }
                    $seen[$cursor] = true;
                    $fresh = $account->fresh();
                    if (! InstagramWebhooks::connected($fresh) || $fresh->inboxGeneration() !== $generation) {
                        throw new VerificationFailed('account_mismatch', 'Connection changed.');
                    }
                    [$page, $cursor] = $client->conversations($fresh, $cursor);
                    foreach ($this->index($account, $page) as $id => $threads) {
                        $index[$id] = ($index[$id] ?? []) + $threads;
                    }
                } while ($cursor !== null);
                Cache::put($key, Crypt::encrypt($index), 45);
            }
        } finally {
            $lock->release();
        }

        return $this->unique(($matches[$peer] ?? []) + ($index[$peer] ?? []));
    }

    private function index(InstagramAccount $account, array $rows): array
    {
        $index = [];
        foreach ($rows as $row) {
            try {
                $id = MessagingClient::identifier($row['id'] ?? null);
                $participant = $this->store->participant($account, $row);
                $index[$participant['id']][$id] = ['id' => $id, 'participants' => $row['participants']];
            } catch (RuntimeException) {
                continue;
            }
        }

        return $index;
    }

    private function unique(array $matches): array
    {
        if (count($matches) !== 1) {
            throw new VerificationFailed($matches ? 'ambiguous' : 'no_match', 'Conversation unresolved.');
        }

        return reset($matches);
    }

    public function save(InstagramAccount $a, array $conversation, #[\SensitiveParameter] array $payload, CarbonImmutable $time): void
    {
        $peer = $payload['peer'];
        $outgoing = $payload['out'];
        $source = $payload['message'];
        $mid = MessagingClient::identifier($source['mid']);
        $hash = hash('sha256', $mid);
        $thread = $a->conversations()->where('external_hash', hash('sha256', $conversation['id']))->first();
        if ($a->conversations()->whereHas('contact', fn ($q) => $q->where('participant_id', $peer))
            ->where('external_hash', '!=', hash('sha256', $conversation['id']))->exists()) {
            throw new VerificationFailed('ambiguous', 'Mapping changed.');
        }
        $existing = $thread?->messages()->where('external_hash', $hash)->first();
        if ($existing) {
            if ($existing->direction !== ($outgoing ? 'outgoing' : 'incoming') || $thread->contact->participant_id !== $peer) {
                throw new VerificationFailed('account_mismatch', 'Message identity mismatch.');
            }
            if ($outgoing) {
                InboxReplies::reconcile($existing);
            }

            return;
        }

        $message = [
            'id' => $mid, 'created_time' => $time->timestamp,
            'from' => ['id' => $outgoing ? $a->instagram_user_id : $peer],
            'to' => ['data' => [['id' => $outgoing ? $peer : $a->instagram_user_id]]],
            'message' => $source['text'] ?? null, 'is_unsupported' => ! empty($source['is_unsupported']),
        ];
        $story = $source['reply_to']['story'] ?? null;
        if (is_array($story)) {
            $message['story'] = ['reply' => ['id' => $story['id'] ?? null]];
        }
        foreach ($source['attachments'] ?? [] as $attachment) {
            $type = $attachment['type'] ?? '';
            $url = $attachment['payload']['url'] ?? null;
            if (in_array($type, ['image', 'video'], true)) {
                $message['attachments']['data'][] = [$type.'_data' => ['url' => $url]];
            } elseif ($type === 'audio') {
                // The Inbox represents non-previewable attachments as files.
                $message['attachments']['data'][] = [];
            } elseif (in_array($type, ['share', 'ig_reel', 'reel', 'ig_post', 'ig_story', 'story_mention'], true)) {
                $message['shares']['data'][] = ['type' => $type];
            } else {
                $message['is_unsupported'] = true;
            }
        }
        $conversation['updated_time'] = $time->timestamp;
        $this->store->save($a, $conversation, [], [$message], webhook: true);
        $thread ??= $a->conversations()->where('external_hash', hash('sha256', $conversation['id']))->firstOrFail();
        $saved = $thread->messages()->where('external_hash', $hash)->firstOrFail();
        event(new InstagramMessageReceived($a->id, $thread->id, $saved->id, $saved->direction));
    }
}
