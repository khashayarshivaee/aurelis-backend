<?php

namespace App\Services\Instagram;

use App\Jobs\SyncInstagramInbox;
use App\Models\InstagramAccount;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class InboxSync
{
    public function __construct(private MessagingClient $client, private InboxStore $store) {}

    private function key(InstagramAccount $a): string
    {
        return 'ig-inbox:'.hash('sha256', $a->inboxScope().':'.$a->publishing_epoch.':'.$a->getRawOriginal('access_token'));
    }

    public function status(InstagramAccount $a): array
    {
        $key = $this->key($a);
        $data = Cache::get($key, ['state' => 'idle']);
        if (in_array($data['state'], ['queued', 'running'], true) && ! Cache::has($key.':active')) {
            return ['state' => 'failed'];
        }

        return $data;
    }

    public function start(InstagramAccount $a, string $mode, ?int $id): void
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');
        abort_unless(in_array($driver, ['redis', 'database', 'sqs', 'beanstalkd'], true), 503, 'An asynchronous worker is required.');
        $key = $this->key($a);
        abort_if(Cache::has($key.':cooldown'), 429, 'Wait before synchronizing again.');
        $lock = Cache::lock($key.':dispatch', 10);
        abort_unless($lock->get(), 409, 'Inbox synchronization is busy.');
        try {
            abort_if(Cache::has($key.':active'), 409, 'Inbox synchronization is busy.');
            $job = new SyncInstagramInbox($a->id, $key, bin2hex(random_bytes(16)), $mode, $id);
            Cache::put($key.':active', $job->owner, 1200);
            Cache::put($key, ['state' => 'queued', 'processed' => 0], 3600);
            try {
                Bus::dispatch($job);
            } catch (Throwable) {
                $this->finish($job, 'failed');
                abort(503, 'Unable to start inbox synchronization.');
            }
        } finally {
            $lock->release();
        }
    }

    private function account(SyncInstagramInbox $job, bool $lock = false): InstagramAccount
    {
        $a = InstagramAccount::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($job->accountId);
        if ($this->key($a) !== $job->key || $a->connectionStatus() !== 'connected' || $a->provider !== 'facebook' || Cache::get($job->key.':active') !== $job->owner) {
            throw new RuntimeException('account_changed');
        }

        return $a;
    }

    public function run(SyncInstagramInbox $job): void
    {
        $key = $job->key;
        $lock = Cache::lock($key.':work', 660);
        if (! $lock->get()) {
            return;
        }
        $next = null;
        try {
            if (Cache::get($key.':active') !== $job->owner) {
                return;
            }
            $a = $this->account($job);
            $progress = Cache::get($key);
            $progress['state'] = 'running';
            Cache::put($key, $progress, 3600);
            $this->client->verify($a);
            $after = null;
            if ($job->conversationId !== null) {
                $thread = $a->conversations()->findOrFail($job->conversationId);
                $items = [$this->client->conversation($a, $thread->external_id)];
            } else {
                [$items,$after] = $this->client->conversations($a, $job->cursor);
            }
            // Fetch known timestamps once per page. Only fetch details for changed threads.
            $known = $a->conversations()
                ->whereIn('external_hash', array_map(fn ($item) => hash('sha256', MessagingClient::identifier($item['id'] ?? null)), $items))
                ->get(['external_hash', 'activity_at'])->keyBy('external_hash');
            foreach ($items as $item) {
                $a = $this->account($job);
                $external = MessagingClient::identifier($item['id'] ?? null);
                $other = $this->store->participant($a, $item);
                $existing = $known->get(hash('sha256', $external));
                if (! $job->conversationId && $job->mode === 'incremental' && $existing && $existing->activity_at->gte($this->store->time($item['updated_time']))) {
                    continue;
                }
                $messages = $this->client->messages($a, $external);
                $profile = $this->client->profile($this->account($job), $other['id']);
                DB::transaction(function () use ($job, $item, $profile, $messages) {
                    $this->store->save($this->account($job, true), $item, $profile, $messages);
                });
                $progress['processed']++;
                Cache::put($key, $progress, 3600);
            }
            if ($after !== null) {
                if ($job->page >= 9999 || ! Cache::add($key.':cursor:'.hash('sha256', $job->runId.$after), true, 86400)) {
                    throw new RuntimeException('invalid_page');
                }
                $next = new SyncInstagramInbox($a->id, $key, bin2hex(random_bytes(16)), $job->mode, null, $after, $job->page + 1, $job->runId);
                Cache::put($key.':active', $next->owner, 1200);
            } else {
                $this->finish($job, 'success');
            }
        } catch (VerificationFailed $e) {
            if ($e->reason === 'rate_limited') {
                Cache::put($key.':cooldown', true, 60);
            }
            $this->finish($job, $e->reason);
        } catch (Throwable) {
            // Provider payloads and SQL exceptions must never reach failed_jobs or the logger.
            $this->finish($job, 'failed');
        } finally {
            $lock->release();
        }
        if ($next) {
            try {
                Bus::dispatch($next);
            } catch (Throwable) {
                $this->finish($next, 'failed');
            }
        }
    }

    public function finish(SyncInstagramInbox $job, string $state): void
    {
        if (Cache::get($job->key.':active') !== $job->owner) {
            return;
        }
        Cache::put($job->key, [
            'state' => $state,
            'processed' => Cache::get($job->key)['processed'] ?? 0,
            'finished_at' => now()->toISOString(),
        ], 86400);
        Cache::forget($job->key.':active');
    }
}
