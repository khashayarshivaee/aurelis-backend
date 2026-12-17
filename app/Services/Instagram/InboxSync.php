<?php

namespace App\Services\Instagram;

use App\Jobs\SyncInstagramInbox;
use App\Models\InstagramAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class InboxSync
{
    public function __construct(private MessagingClient $client, private InboxStore $store) {}

    private function runs(InstagramAccount $a): Builder
    {
        return DB::table('instagram_inbox_runs')->where('instagram_account_id', $a->id)->where('generation', $a->inboxGeneration());
    }

    public function status(InstagramAccount $a): array
    {
        $run = $this->runs($a)->first(['progress', 'owner', 'lease_until']);
        $data = $run ? json_decode($run->progress, true) : ['state' => 'idle'];
        if ($run?->owner && now()->gte($run->lease_until)) {
            $data['state'] = 'failed';
        }

        return $data + ['synced_at' => $a->inbox_synced_at];
    }

    public function start(InstagramAccount $a, string $mode, ?int $id): void
    {
        abort_unless(InstagramCapabilities::allows($a, 'inbox'), 409, 'Verify Instagram messaging access.');
        $driver = config('queue.connections.'.config('queue.default').'.driver');
        abort_unless(in_array($driver, ['redis', 'database', 'sqs', 'beanstalkd'], true), 503, 'An asynchronous worker is required.');
        $job = DB::transaction(function () use ($a, $mode, $id) {
            $current = InstagramAccount::lockForUpdate()->findOrFail($a->id);
            abort_unless($current->inboxReady() && $a->inboxGeneration() === $current->inboxGeneration(), 409);
            $run = $this->runs($current)->first();
            abort_if($run?->owner && now()->lt($run->lease_until), 409, 'Inbox synchronization is busy.');
            abort_if(Cache::has($current->inboxGeneration().':cooldown'), 429, 'Wait before synchronizing again.');
            $job = new SyncInstagramInbox($current->id, $current->inboxGeneration(), bin2hex(random_bytes(16)));
            if ($run?->owner && $run->checkpoint && $id === null && $mode === 'incremental' && json_decode($run->progress, true)['mode'] !== 'individual') {
                // A worker or dispatcher disappeared. Rotate ownership and resume the last committed step.
                $this->runs($current)->update(['owner' => $job->owner, 'lease_until' => now()->addMinutes(15)]);

                return $job;
            }
            if (! $current->inbox_full_synced_at) {
                $mode = 'full';
                $id = null;
            }
            $progress = ['state' => 'queued', 'mode' => $id ? 'individual' : $mode, 'pages' => 0, 'discovered' => 0, 'processed' => 0, 'skipped' => 0, 'failed' => 0, 'messages_stored' => 0];
            DB::table('instagram_inbox_runs')->updateOrInsert(['instagram_account_id' => $current->id], [
                'generation' => $job->key, 'owner' => $job->owner, 'lease_until' => now()->addMinutes(15),
                'progress' => json_encode($progress), 'seen' => null,
                'checkpoint' => Crypt::encrypt(['id' => $id, 'cursor' => null, 'pending' => [], 'retries' => 0]),
            ]);

            return $job;
        });
        if (! $this->dispatch($job)) {
            abort(503, 'Unable to start inbox synchronization.');
        }
    }

    private function dispatch(SyncInstagramInbox $job): bool
    {
        try {
            Bus::dispatch($job);

            return true;
        } catch (Throwable) {
            $this->finish($job, 'failed');

            return false;
        }
    }

    private function account(SyncInstagramInbox $job, bool $lock = false): InstagramAccount
    {
        $a = InstagramAccount::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($job->accountId);
        if (! $a->inboxReady() || $a->inboxGeneration() !== $job->key || ! $this->owned($job)->exists()) {
            throw new RuntimeException('account_changed');
        }

        return $a;
    }

    public function run(SyncInstagramInbox $job): void
    {
        $lock = Cache::lock('inbox:'.$job->owner, 660);
        if (! $lock->get()) {
            $job->release(60);

            return;
        }
        try {
            $a = $this->account($job);
            $run = $this->owned($job)->firstOrFail(['progress', 'checkpoint']);
            $p = json_decode($run->progress, true);
            $work = Crypt::decrypt($run->checkpoint);
            $p['state'] = 'running';
            unset($p['retry_at']);
            $this->owned($job)->update(['progress' => json_encode($p), 'lease_until' => now()->addMinutes(15)]);
            $next = $this->step($job, $a, $work, $p);
            if ($next) {
                $this->dispatch($next);
            }
        } catch (Throwable) {
            $this->finish($job, 'failed');
        } finally {
            $lock->release();
        }
    }

    private function discover(SyncInstagramInbox $job, InstagramAccount $a, array &$work, array &$p): array
    {
        $this->client->verify($a);
        $a = $this->account($job);
        if ($work['id']) {
            $thread = $a->conversations()->findOrFail($work['id']);
            $items = [$this->client->conversation($a, $thread->external_id)];
            $cursor = null;
        } else {
            [$items,$cursor] = $this->client->conversations($a, $work['cursor']);
        }
        $seen = json_decode($this->runs($a)->value('seen') ?? '[]', true);
        if ($cursor !== null) {
            $key = 'cursor:'.hash('sha256', $cursor);
            if (isset($seen[$key]) || $p['pages'] >= 9999) {
                throw new RuntimeException('invalid_page');
            }
            $seen[$key] = true;
        }
        $work['cursor'] = $cursor;
        $p['pages']++;
        $unique = [];
        foreach ($items as $item) {
            try {
                $hash = hash('sha256', MessagingClient::identifier($item['id'] ?? null));
            } catch (RuntimeException) {
                $p['failed']++;

                continue;
            }
            if (! isset($seen[$hash])) {
                $seen[$hash] = true;
                $unique[$hash] = $item;
            }
        }
        $p['discovered'] += count($unique);
        $known = $p['mode'] === 'incremental' ? $a->conversations()->whereIn('external_hash', array_keys($unique))->with('contact')->get()->keyBy('external_hash') : collect();
        foreach ($unique as $hash => $item) {
            try {
                $other = $this->store->participant($a, $item);
                $activity = $this->store->time($item['updated_time'] ?? null);
                $existing = $known->get($hash);
                if ($existing && $existing->contact->participant_id === $other['id'] && ($existing->provider_activity_at ?? $existing->activity_at)->gte($activity)) {
                    $p['skipped']++;
                } else {
                    $work['pending'][] = array_intersect_key($item, array_flip(['id', 'updated_time', 'participants']));
                }
            } catch (Throwable) {
                $p['failed']++;
            }
        }

        return $seen;
    }

    private function step(SyncInstagramInbox $job, InstagramAccount $a, array $work, array $p): ?SyncInstagramInbox
    {
        $seen = null;
        $snapshot = null;
        $delay = 0;
        $processing = ! empty($work['pending']);
        try {
            if (! $processing) {
                $seen = $this->discover($job, $a, $work, $p);
            } else {
                $item = $work['pending'][0];
                $other = $this->store->participant($a, $item);
                $messages = $this->client->messages($a, $item['id'], fn () => $this->account($job));
                $profile = $this->client->profile($this->account($job), $other['id']);
                $snapshot = [$item, $profile, $messages];
            }
        } catch (RuntimeException $e) {
            $reason = $e instanceof VerificationFailed ? $e->reason : $e->getMessage();
            if (in_array($reason, ['rate_limited', 'unavailable'], true)) {
                $wait = max($e instanceof VerificationFailed ? $e->retryAfter ?? 0 : 0, 15 * (1 + $work['retries']));
                if ($reason === 'rate_limited' || $wait > 900) {
                    Cache::put($job->key.':cooldown', true, $wait);
                }
                if ($work['retries'] < 2 && $wait <= 900) {
                    $delay = $wait;
                    $work['retries']++;
                    $p['retry_at'] = now()->addSeconds($delay)->toISOString();
                } elseif ($reason === 'rate_limited' || $wait > 900 || ! $processing) {
                    $this->finish($job, $reason === 'rate_limited' ? $reason : 'failed');

                    return null;
                }
            } elseif (! $processing || in_array($reason, ['token_rejected', 'permission_denied', 'account_changed', 'disconnected', 'account_mismatch'], true)) {
                $this->finish($job, $e instanceof VerificationFailed ? $e->reason : 'failed');

                return null;
            }
            if (! $delay) {
                $p['failed']++;
                $p['last_error'] = $reason === 'provider_rejected' ? 'provider_rejected' : 'failed';
            }
        }

        return DB::transaction(function () use ($job, $work, $p, $processing, $snapshot, $seen, $delay) {
            $a = $this->account($job, true);
            if (! $delay) {
                $work['retries'] = 0;
                if ($processing) {
                    array_shift($work['pending']);
                    if ($snapshot) {
                        try {
                            $p['messages_stored'] += DB::transaction(fn () => $this->store->save($a, ...$snapshot));
                            $p['processed']++;
                        } catch (Throwable $e) {
                            // The savepoint rolls back this thread only. Database outages still stop the run.
                            if ($e instanceof QueryException) {
                                throw $e;
                            }
                            $p['failed']++;
                        }
                    }
                }
                if (! $work['pending'] && $work['cursor'] === null) {
                    $state = $p['failed'] ? ($p['processed'] || $p['skipped'] ? 'partial' : ($p['last_error'] ?? 'failed')) : 'success';
                    if ($state === 'success') {
                        $a->inbox_access_failed = false;
                        $a->inbox_synced_at = now();
                        if ($p['mode'] === 'full') {
                            $a->inbox_full_synced_at = now();
                        }
                        $a->saveOrFail();
                    }
                    $this->complete($job, $p, $state);

                    return null;
                }
            }
            $next = new SyncInstagramInbox($job->accountId, $job->key, bin2hex(random_bytes(16)));
            if ($delay) {
                $next->delay($delay);
            }
            $values = ['progress' => json_encode($p), 'checkpoint' => Crypt::encrypt($work), 'owner' => $next->owner, 'lease_until' => now()->addSeconds(900 + $delay)];
            if ($seen !== null) {
                $values['seen'] = json_encode($seen);
            }
            $this->owned($job)->update($values);

            return $next;
        });
    }

    public function finish(SyncInstagramInbox $job, string $state): void
    {
        DB::transaction(function () use ($job, $state) {
            $a = InstagramAccount::lockForUpdate()->find($job->accountId);
            $progress = $this->owned($job)->value('progress');
            if (! $progress) {
                return;
            }
            if ($a?->inboxGeneration() === $job->key && in_array($state, ['token_rejected', 'permission_denied', 'account_mismatch'], true)) {
                InstagramCapabilities::failure($a, 'inbox', $state);
                $a->inbox_access_failed = true;
                $a->saveOrFail();
            }
            $this->complete($job, json_decode($progress, true), $state);
        });
    }

    private function owned(SyncInstagramInbox $job): Builder
    {
        return DB::table('instagram_inbox_runs')->where('instagram_account_id', $job->accountId)
            ->where('generation', $job->key)->where('owner', $job->owner);
    }

    private function complete(SyncInstagramInbox $job, array $p, string $state): void
    {
        $p['state'] = $state;
        $p['finished_at'] = now()->toISOString();
        unset($p['retry_at']);
        $this->owned($job)->update(['progress' => json_encode($p), 'owner' => null, 'lease_until' => null, 'checkpoint' => null, 'seen' => null]);
    }
}
