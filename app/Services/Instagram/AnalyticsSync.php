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

    private const ACCOUNT_REQUEST_BUDGET = 30;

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

    public function start(InstagramAccount $a, string $from, string $to, ?string $mode = null): void
    {
        abort_unless(InstagramCapabilities::allows($a, 'analytics'), 409, 'Verify Instagram Insights access.');
        $key = $this->key($a);
        $lock = Cache::lock($key.':lock', self::LEASE);
        if (! $lock->get()) {
            throw new HttpException(409, 'Analytics sync already running.');
        }
        $job = new SyncInstagramAnalytics($a->id, $key, $lock->owner(), automatic: $mode !== null);
        try {
            $tasks = match ($mode) {
                'account' => InsightRegistry::recent($from, $to),
                'insights' => $this->mediaTasks($a, $key),
                default => InsightRegistry::plan($from, $to),
            };
            if ($mode === 'insights' && ! $tasks) {
                $lock->release();

                return;
            }
            $maxId = $mode === null ? ($a->activeMedia()->max('id') ?? 0) : 0;
            $total = count($tasks) + ($maxId ? $a->activeMedia()->where('id', '<=', $maxId)->count() : 0);
            Cache::put($job->statusKey(), ['state' => 'queued', 'processed' => 0, 'total' => $total, 'unavailable' => [], 'from' => $from, 'to' => $to], self::LEASE);
            $work = compact('tasks', 'maxId', 'mode') + ['cursor' => 0, 'step' => 0, 'unsupported' => []];
            if ($mode === 'account') {
                $work['remaining'] = self::ACCOUNT_REQUEST_BUDGET;
            }
            Cache::put($key.':work', $work, self::LEASE);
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
            Cache::put($job->statusKey(), ['state' => $state] + Cache::get($job->statusKey(), []), 86400);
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

    private function mediaTasks(InstagramAccount $a, string $key): array
    {
        $budget = max(1, min(200, config('services.instagram.sync.budget')));
        $cursor = Cache::get($key.':cursor', 0);
        $posts = $a->activeMedia()
            ->leftJoin('instagram_media_insights as insights', 'insights.instagram_media_id', '=', 'instagram_media.id')
            ->whereIn('kind', ['image', 'video', 'carousel', 'reel'])
            ->where(function ($query) {
                $query->whereNull('insights.synced_at')
                    ->orWhere('insights.synced_at', '<', now()->subDays(30))
                    ->orWhere(function ($recent) {
                        $recent->where('insights.synced_at', '<', now()->subHours(20))
                            ->where(fn ($date) => $date->whereNull('published_at')->orWhere('published_at', '>=', now()->subDays(30)));
                    });
            })
            ->orderByRaw('CASE WHEN instagram_media.id > ? THEN 0 ELSE 1 END', [$cursor])
            ->orderBy('instagram_media.id')->limit($budget)->get(['instagram_media.*']);

        return $posts->map(fn ($post) => [
            'kind' => 'media', 'id' => $post->media_id, 'format' => $post->kind,
            'metrics' => InsightRegistry::media($post->kind), 'cursor' => $post->id,
        ])->all();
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
            if ($job->automatic && ! AutomaticSync::eligible($a, 'analytics')) {
                throw new RuntimeException;
            }
            $charge = null;
            if (isset($work['remaining'])) {
                $charge = static function () use (&$work): void {
                    $work['remaining']--;
                };
                $charge();
            }
            $data = $kind === 'profile'
                ? $this->client->profile($a->instagram_user_id, InstagramCredentials::token($a, 'analytics'), InstagramCredentials::facebookGraph($a), $a->unified_login ?? false, $charge)
                : $this->client->insights($a, $task['id'] ?? $a->instagram_user_id, InsightRegistry::query($task));
        } catch (VerificationFailed $e) {
            if ($kind === 'profile' || $e->reason !== 'provider_rejected' || $e->providerCode !== 100) {
                throw $e;
            }
            if (($work['mode'] ?? null) === 'insights') {
                return ['unsupported:'.$group];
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
                $status = Cache::get($job->statusKey());
                $status['state'] = 'running';
                $limit = max(1, min(4, intdiv(45, max(1, (int) config('services.instagram.timeout')))));
                for ($i = 0; $i < $limit; $i++) {
                    $this->fill($a, $work);
                    if ($work['tasks'] && ($work['remaining'] ?? null) === 0) {
                        $status['unavailable'][] = 'request_budget_exhausted';
                        Cache::put($job->statusKey(), $status, self::LEASE);
                        $this->finish($job, 'partial');

                        return;
                    }
                    if (! $work['tasks']) {
                        $partial = (bool) $status['unavailable'];
                        if (! $partial && ! $job->automatic) {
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
                    if (isset($task['cursor'])) {
                        Cache::put($key.':cursor', $task['cursor'], now()->addDays(90));
                    }
                    $status['total'] += count($work['tasks']) - $before;
                    $status['processed']++;
                    $status['unavailable'] = array_values(array_unique([...$status['unavailable'], ...$missing]));
                    Cache::put($job->statusKey(), $status, self::LEASE);
                }
                $work['step']++;
                Cache::put($key.':work', $work, self::LEASE);
                $job = new SyncInstagramAnalytics($a->id, $key, $job->owner, $work['step'], $job->automatic);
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
            $this->finish($job, isset($a) && AutomaticSync::throttle($a, $e) ? 'rate_limited' : 'failed');
        } catch (Throwable) {
            $this->finish($job, 'failed');
        }
    }
}
