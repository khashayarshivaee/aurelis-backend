<?php

namespace App\Services\Instagram;

use App\Jobs\SyncInstagramAnalytics;
use App\Models\InstagramAccount;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class AnalyticsSync
{
    private const LEASE = 3600;

    public function __construct(private MetaClient $client, private InsightStore $store) {}

    private function key(InstagramAccount $a): string
    {
        return 'ig-analytics:'.hash('sha256', implode(':', InsightStore::scope($a)).':'.InstagramCredentials::generation($a));
    }

    public function status(InstagramAccount $a): array
    {
        return Cache::get($this->key($a), []) + ['state' => 'idle', 'processed' => 0, 'total' => 0, 'unavailable' => [], 'connection' => $a->connectionStatus(),
            'refresh_allowed' => InstagramCapabilities::allows($a, 'analytics'), 'access' => InstagramCapabilities::states($a)['analytics'], 'permission' => InsightRegistry::PERMISSIONS[InstagramCredentials::facebookGraph($a) ? 'facebook' : 'instagram'], 'last_synced_at' => $a->analytics_synced_at?->toISOString()];
    }

    public function start(InstagramAccount $a, string $from, string $to): void
    {
        abort_unless(InstagramCapabilities::allows($a, 'analytics'), 409, 'Verify Instagram Insights access.');
        $key = $this->key($a);
        $lock = Cache::lock($key.':lock', self::LEASE);
        if (! $lock->get()) {
            throw new HttpException(409, 'Analytics sync already running.');
        }
        $job = new SyncInstagramAnalytics($a->id, $key, $lock->owner());
        try {
            $tasks = InsightRegistry::plan($from, $to);
            $maxId = $a->activeMedia()->max('id') ?? 0;
            $total = count($tasks) + $a->activeMedia()->where('id', '<=', $maxId)->count();
            Cache::put($key, ['state' => 'queued', 'processed' => 0, 'total' => $total, 'unavailable' => [], 'from' => $from, 'to' => $to], self::LEASE);
            Cache::put($key.':work', compact('tasks', 'maxId') + ['cursor' => 0, 'step' => 0, 'unsupported' => []], self::LEASE);
            Bus::dispatch($job);
        } catch (Throwable) {
            $this->finish($job, 'failed');
            throw new HttpException(503, 'Unable to dispatch analytics.');
        }
    }

    private function owns(SyncInstagramAnalytics $job): bool
    {
        return Cache::restoreLock($job->key.':lock', $job->owner)->isOwnedByCurrentProcess();
    }

    public function finish(SyncInstagramAnalytics $job, string $state): void
    {
        $lock = Cache::restoreLock($job->key.':lock', $job->owner);
        if ($lock->isOwnedByCurrentProcess()) {
            Cache::put($job->key, ['state' => $state] + Cache::get($job->key, []), 86400);
            Cache::forget($job->key.':work');
            $lock->release();
        }
    }

    private function account(SyncInstagramAnalytics $job, bool $locked = false): InstagramAccount
    {
        $query = InstagramAccount::query();
        $account = ($locked ? $query->lockForUpdate() : $query)->findOrFail($job->accountId);
        if (! $this->owns($job) || $this->key($account) !== $job->key || $account->connectionStatus() !== 'connected') {
            throw new RuntimeException;
        }

        return $account;
    }

    private function fill(InstagramAccount $a, array &$work): void
    {
        if ($work['tasks'] || $work['cursor'] >= $work['maxId']) {
            return;
        }
        $media = $a->activeMedia()->whereBetween('id', [$work['cursor'] + 1, $work['maxId']])->orderBy('id')->limit(20)->get();
        foreach ($media as $post) {
            $work['cursor'] = $post->id;
            $work['tasks'][] = ['kind' => 'media', 'id' => $post->media_id, 'format' => $post->kind, 'metrics' => InsightRegistry::media($post->kind)];
        }
    }

    private function process(SyncInstagramAnalytics $job, InstagramAccount $a, array $task, array &$work): array
    {
        $kind = $task['kind'];
        $group = $task['format'] ?? $kind;
        if (($work['limited'] ?? false) && (in_array($kind, ['activity', 'audience'], true) || ($task['metrics'] ?? []) === ['follows_and_unfollows'])) {
            return ['insufficient_audience'];
        }
        if ($kind !== 'profile') {
            $task['metrics'] = array_values(array_diff($task['metrics'], $work['unsupported'][$group] ?? []));
            if (! $task['metrics']) {
                return [];
            }
        }
        try {
            InstagramCredentials::ensureCurrent($a);
            $data = $kind === 'profile'
                ? $this->client->profile($a->instagram_user_id, InstagramCredentials::token($a, 'analytics'), InstagramCredentials::facebookGraph($a), $a->unified_login ?? false)
                : $this->client->insights($a, $task['id'] ?? $a->instagram_user_id, InsightRegistry::query($task));
        } catch (VerificationFailed $e) {
            if ($kind === 'profile' || $e->reason !== 'provider_rejected' || $e->providerCode !== 100) {
                throw $e;
            }
            // Isolate invalid metric names. Do not lose unrelated fields from a rejected group.
            if (count($task['metrics']) > 1) {
                foreach ($task['metrics'] as $metric) {
                    array_unshift($work['tasks'], ['metrics' => [$metric]] + $task);
                }

                return [];
            }
            $metric = $task['metrics'][0];
            if ($kind === 'account') {
                $work['unsupported'][$group][] = $metric;
            }

            return ['unsupported:'.($task['dimension'] ?? $metric)];
        }

        if ($kind === 'profile') {
            $work['limited'] = isset($data['followers_count']) && $data['followers_count'] < 100;
        }

        return DB::transaction(fn () => $this->store->record($this->account($job, true), $task, $data));
    }

    public function run(SyncInstagramAnalytics $job): void
    {
        $key = $job->key;
        if (! $this->owns($job)) {
            return;
        }
        try {
            do {
                $work = Cache::get($key.':work');
                if (! $work || $work['step'] !== $job->step) {
                    return;
                }
                $a = $this->account($job);
                $status = Cache::get($key);
                $status['state'] = 'running';
                $limit = max(1, min(4, intdiv(45, max(1, (int) config('services.instagram.timeout')))));
                for ($i = 0; $i < $limit; $i++) {
                    $this->fill($a, $work);
                    if (! $work['tasks']) {
                        $partial = (bool) $status['unavailable'];
                        if (! $partial) {
                            DB::transaction(function () use ($job) {
                                $current = $this->account($job, true);
                                $current->analytics_synced_at = now();
                                $current->saveOrFail();
                            });
                        }
                        $this->finish($job, $partial ? 'partial' : 'success');

                        return;
                    }
                    $task = array_shift($work['tasks']);
                    $before = count($work['tasks']);
                    $missing = $this->process($job, $a, $task, $work);
                    $status['total'] += count($work['tasks']) - $before;
                    $status['processed']++;
                    $status['unavailable'] = array_values(array_unique([...$status['unavailable'], ...$missing]));
                    Cache::put($key, $status, self::LEASE);
                }
                $work['step']++;
                Cache::put($key.':work', $work, self::LEASE);
                $job = new SyncInstagramAnalytics($a->id, $key, $job->owner, $work['step']);
            } while (config('queue.default') === 'sync');
            Bus::dispatch($job);
        } catch (VerificationFailed $e) {
            InstagramCapabilities::failure($a, 'analytics', $e->reason);
            $state = match ($e->reason) {
                'token_expired' => 'expired',
                'token_rejected' => 'revoked',
                'permission_denied' => 'permission_denied',
                default => 'failed',
            };
            if (! $a->unified_login && in_array($state, ['expired', 'revoked'], true)) {
                InstagramAccount::whereKey($a->id)->where('unified_login', false)->where('access_token', $a->getRawOriginal('access_token'))->update(['status' => $state]);
            }
            $this->finish($job, $state);
        } catch (HttpException $e) {
            $this->finish($job, isset($e->getHeaders()['Retry-After']) ? 'rate_limited' : 'failed');
        } catch (Throwable) {
            $this->finish($job, 'failed');
        }
    }
}
