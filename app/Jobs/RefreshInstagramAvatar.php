<?php

namespace App\Jobs;

use App\Models\InstagramAccount;
use App\Services\Instagram\InboxRealtime;
use App\Services\Instagram\InboxStore;
use App\Services\Instagram\InstagramWebhooks;
use App\Services\Instagram\MessagingClient;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class RefreshInstagramAvatar implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 15;

    public function __construct(
        public int $accountId,
        public int $conversationId,
        private string $generation,
    ) {}

    private function key(): string
    {
        return "instagram:avatar:{$this->generation}:{$this->conversationId}";
    }

    public static function enqueue(InstagramAccount $account, int $thread): void
    {
        try {
            if (! InstagramWebhooks::connected($account) || ! in_array(config('queue.default'), ['redis', 'database'], true)) {
                return;
            }
            $job = new self($account->id, $thread, $account->inboxGeneration());
            if (! Cache::has($job->key()) && Cache::add($job->key().':queued', true, 60)) {
                Queue::pushOn('default', $job);
            }
        } catch (Throwable) {
            logger()->warning('Instagram avatar enqueue failed.');
        }
    }

    public function handle(MessagingClient $client, InboxStore $store, InboxRealtime $realtime): void
    {
        try {
            $key = $this->key();
            $cooldown = 'instagram:avatars:'.$this->generation.':cooldown';
            if (Cache::has($cooldown) || Cache::has($this->generation.':cooldown') || ! Cache::add($key, true, 300)) {
                return;
            }
            $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->find($this->accountId);
            if (! InstagramWebhooks::connected($account) || $account->inboxGeneration() !== $this->generation) {
                return;
            }
            $contact = $account->conversations()->find($this->conversationId)?->contact;
            if (! $contact || $contact->instagram_account_id != $account->id || $contact->instagram_user_id !== $account->instagram_user_id) {
                return;
            }
            $profile = $client->bounded(1)->profile($account, $contact->participant_id);
            $url = $store->avatarSource($account, $profile);
            if ($url === null) {
                return;
            }

            $saved = DB::transaction(function () use ($contact, $url) {
                $fresh = InstagramAccount::where('slot', InstagramAccount::SLOT)->lockForUpdate()->find($this->accountId);
                if (! InstagramWebhooks::connected($fresh) || $fresh->inboxGeneration() !== $this->generation) {
                    return false;
                }
                $thread = $fresh->conversations()->where('instagram_contact_id', $contact->id)->lockForUpdate()->find($this->conversationId);
                $current = $thread?->contact()->lockForUpdate()->first();
                if (! $current || $current->participant_id !== $contact->participant_id
                    || $current->getRawOriginal('avatar') !== $contact->getRawOriginal('avatar')) {
                    return false;
                }
                $current->avatar = $url;

                return $current->saveOrFail();
            });
            if ($saved) {
                Cache::put($key, true, 86400);
                DB::afterCommit(fn () => $realtime->notify($this->accountId, $this->conversationId, 'summary'));
            }
        } catch (VerificationFailed $e) {
            if ($e->retryAfter || in_array($e->reason, ['token_rejected', 'permission_denied', 'rate_limited'], true)) {
                Cache::put($cooldown, true, max(300, (int) $e->retryAfter));
            }
        } catch (Throwable) {
            logger()->warning('Instagram avatar refresh failed.');
        }
    }
}
