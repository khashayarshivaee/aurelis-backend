<?php

namespace App\Services\Instagram;

use App\Events\InstagramMessageReceived;
use App\Http\Requests\SendInstagramReplyRequest;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\InstagramMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class InboxReplies
{
    public function __construct(private MessagingClient $client, private ReplyMedia $media) {}

    public function eligibility(InstagramAccount $a, InstagramConversation $thread): array
    {
        $contact = $thread->contact;
        $last = $thread->messages()->where('direction', 'incoming')->whereIn('content_kind', ['text', 'attachment', 'share', 'story'])->latest('sent_at')->first();
        $expiry = $last?->sent_at->addHours(24);
        $reason = match (true) {
            ! $a->inboxReady() || ! $a->unified_login || $a->inbox_provider !== 'unified' || $a->inbox_access_failed || config('services.instagram.version') !== 'v24.0' || ! preg_match('/^[1-9]\d{0,31}$/D', $a->instagram_user_id ?? '') => 'connection',
            InstagramCapabilities::states($a)['inbox'] !== 'available' || ! in_array('instagram_manage_messages', $a->connection_snapshot['permissions'] ?? [], true) => 'permission',
            $thread->scope !== $a->inboxScope() || $contact->instagram_account_id !== $a->id || $contact->instagram_user_id !== $a->instagram_user_id || $contact->facebook_page_id !== ($a->facebook_page_id ?? '') || ! preg_match('/^[1-9]\d{0,31}$/D', $contact->participant_id) || $contact->participant_id === $a->instagram_user_id => 'participant',
            ! $last || $last->sent_at->isFuture() => 'unknown',
            now()->gte($expiry) => 'closed',
            default => null,
        };
        if (! $reason) {
            try {
                InstagramCredentials::token($a, 'inbox');
            } catch (Throwable) {
                $reason = 'connection';
            }
        }

        return [
            'generation' => $a->inboxGeneration(),
            'can_reply' => ! $reason,
            'reply_disabled_reason' => $reason,
            'reply_window_expires_at' => $expiry,
            'supported_attachment_types' => array_keys(ReplyMedia::TYPES),
            'max_text_length' => 1000,
        ];
    }

    private function result(object $row): array
    {
        $status = $row->status;
        if (in_array($status, ['pending', 'sending'], true) && $row->updated_at < now()->subMinutes(2)->toDateTimeString()) {
            $status = 'unknown';
        }

        return ['client_id' => $row->client_id, 'status' => $status, 'attempt' => $row->attempt, 'reason' => $row->reason, 'message_id' => $row->instagram_message_id, 'created_at' => CarbonImmutable::parse($status === 'sent' ? $row->updated_at : $row->created_at, 'UTC')->toISOString()];
    }

    public function recent(InstagramConversation $thread, int $user): array
    {
        return DB::table('instagram_replies')->where('instagram_conversation_id', $thread->id)->where('user_id', $user)->latest('updated_at')->limit(50)->get()->map($this->result(...))->all();
    }

    // Only the exact provider ID in this thread proves acceptance. Never infer it from text or local time.
    public static function reconcile(InstagramMessage $message): void
    {
        DB::table('instagram_replies')->where('instagram_conversation_id', $message->instagram_conversation_id)
            ->where('provider_hash', $message->external_hash)->where('status', 'unknown')
            ->update(['status' => 'sent', 'instagram_message_id' => $message->id, 'updated_at' => now()]);
    }

    // A worker/process interruption is not evidence that Instagram rejected the write.
    public static function recover(): void
    {
        DB::table('instagram_replies')->whereIn('status', ['pending', 'sending'])
            ->where('updated_at', '<', now()->subMinutes(2))
            ->update(['status' => 'unknown', 'updated_at' => now()]);
    }

    public function send(SendInstagramReplyRequest $request, int $conversation): array
    {
        $key = strtolower($request->validated('client_id'));
        $file = $request->file('attachment');
        $text = $request->validated('text');
        $generation = $request->validated('generation');
        $user = $request->user();
        $hash = hash_hmac('sha256', $file ? 'media:'.hash_file('sha256', $file->getRealPath()) : 'text:'.$text, config('app.key'));
        $record = DB::table('instagram_replies')->where('client_id', $key);
        // All claimants lock the primary account before checking the UUID, including first use.
        [$a,$recipient,$attempt,$existing] = DB::transaction(function () use ($request, $user, $conversation, $generation, $hash, $record, $key) {
            $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->lockForUpdate()->firstOrFail();
            $thread = $a->conversations()->findOrFail($conversation);
            abort_unless($generation === $a->inboxGeneration(), 409);
            $previous = (clone $record)->lockForUpdate()->first();
            $retry = (int) $request->validated('retry_attempt', 0);
            if ($previous) {
                abort_unless($previous->user_id === $user->id && $previous->instagram_conversation_id === $conversation && $previous->generation === $generation && hash_equals($previous->payload_hash, $hash), 409);
                if ($previous->status !== 'failed' || $retry !== $previous->attempt) {
                    return [$a, null, null, $this->result($previous)];
                }
            } else {
                abort_if($retry, 409);
            }
            $eligibility = $this->eligibility($a, $thread);
            if (! $eligibility['can_reply']) {
                return [$a, null, null, ['status' => 'blocked', 'eligibility' => $eligibility]];
            }
            $attempt = $retry + 1;
            $values = ['status' => 'pending', 'reason' => null, 'attempt' => $attempt, 'updated_at' => now()];
            if ($previous) {
                (clone $record)->update($values);
            } else {
                DB::table('instagram_replies')->insert($values + ['client_id' => $key, 'generation' => $generation, 'user_id' => $user->id, 'instagram_conversation_id' => $conversation, 'payload_hash' => $hash, 'created_at' => now()]);
            }

            return [$a, $thread->contact->participant_id, $attempt, null];
        });
        if ($existing) {
            return $existing;
        }

        $status = 'failed';
        $reason = 'upload';
        $providerId = null;
        try {
            $payload = $file ? $this->media->prepare($file) : ['text' => $text];
            $reason = 'eligibility';
            $current = $a->fresh();
            $thread = $current?->conversations()->find($conversation);
            if ($thread && $user->fresh()?->can('administrator') && $current->inboxGeneration() === $generation && $this->eligibility($current, $thread)['can_reply'] && $thread->contact->participant_id === $recipient) {
                $claimed = (clone $record)->where('status', 'pending')->where('attempt', $attempt)
                    ->update(['status' => 'sending', 'updated_at' => now()]);
                if (! $claimed) {
                    return $this->result($record->first());
                }
                $status = 'unknown';
                $reason = null;
                [$status,$reason,$providerId] = $this->client->send($current, $recipient, $payload);
            }
        } catch (Throwable) {
            // Transport errors may contain sensitive URLs or request content. Never rethrow or replay.
        }
        if ($reason === 'token_rejected') {
            InstagramCapabilities::failure($a, 'inbox', $reason);
        }

        return $this->finish($record, $a, $conversation, $status, $reason, $providerId, $text);
    }

    private function finish(Builder $record, InstagramAccount $a, int $conversation, string $status, ?string $reason, ?string $providerId, #[\SensitiveParameter] ?string $text): array
    {
        return DB::transaction(function () use ($record, $a, $conversation, $status, $reason, $providerId, $text) {
            $current = InstagramAccount::lockForUpdate()->find($a->id);
            $thread = $current?->conversations()->find($conversation);
            $providerHash = $providerId ? hash('sha256', $providerId) : null;
            $same = $thread && $current->inboxGeneration() === $a->inboxGeneration();
            $message = null;
            if ($providerHash && $same) {
                $message = $thread->messages()->where('external_hash', $providerHash)->first();
                if ($message) {
                    $status = $message->direction === 'outgoing' ? 'sent' : 'unknown';
                } elseif ($status === 'sent') {
                    $message = new InstagramMessage;
                    $message->forceFill([
                        'instagram_conversation_id' => $thread->id,
                        'external_hash' => $providerHash,
                        'external_id' => $providerId,
                        'body' => $text,
                        'direction' => 'outgoing',
                        'content_kind' => $text === null ? 'attachment' : 'text',
                        'sent_at' => now(),
                        'synced_at' => now(),
                    ])->saveOrFail();
                    $thread->provider_activity_at ??= $thread->activity_at;
                    $thread->activity_at = max($thread->activity_at, now());
                    $thread->saveOrFail();
                    event(new InstagramMessageReceived($a->id, $thread->id, $message->id, 'outgoing'));
                }
            } elseif (! $same) {
                $status = 'unknown';
            }
            (clone $record)->update(['status' => $status, 'reason' => $reason, 'provider_hash' => $providerHash, 'instagram_message_id' => $status === 'sent' ? $message->id : null, 'updated_at' => now()]);
            if (! $same) {
                return ['status' => 'unknown', 'connection_changed' => true];
            }

            return $this->result($record->first());
        });
    }
}
