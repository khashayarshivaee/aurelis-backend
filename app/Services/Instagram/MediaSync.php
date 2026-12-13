<?php

namespace App\Services\Instagram;

use App\Jobs\SyncInstagramMedia;
use App\Models\InstagramAccount;
use App\Models\InstagramMedia;
use App\Models\InstagramMediaChild;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class MediaSync
{
    public function __construct(private MetaClient $client, private MediaNormalizer $normalizer) {}

    private function key(InstagramAccount $account): string
    {
        return 'ig-media:'.$account->id.':'.hash('sha256', $account->provider.':'.$account->instagram_user_id.':'.$account->getRawOriginal('access_token'));
    }

    public function status(?InstagramAccount $account): array
    {
        $state = $account ? Cache::get($this->key($account), []) : [];

        return $state + ['state' => 'idle', 'processed' => 0, 'connection' => $account?->connectionStatus() ?? 'disconnected',
            'total' => $account?->media()->count() ?? 0, 'last_synced_at' => $account?->media_synced_at?->toISOString()];
    }

    public function start(InstagramAccount $account, bool $incremental = false): void
    {
        $key = $this->key($account);
        $lock = Cache::lock($key.':lock', 1200);
        if (! $lock->get()) {
            throw new HttpException(409, 'Content synchronization is already running.');
        }
        try {
            Cache::put($key, ['state' => 'queued'], 1200);
            Bus::dispatch(new SyncInstagramMedia($account->id, $key, $lock->owner(), $incremental && $account->media_synced_at !== null));
        } catch (Throwable) {
            Cache::put($key, ['state' => 'failed'], 3600);
            $lock->release();
            throw new HttpException(503, 'Unable to start synchronization.');
        }
    }

    public function fail(SyncInstagramMedia $job): void
    {
        $lock = Cache::restoreLock($job->key.':lock', $job->owner);
        if ($lock->isOwnedByCurrentProcess()) {
            Cache::put($job->key, ['state' => 'failed'], 3600);
            $lock->release();
        }
    }

    public function run(SyncInstagramMedia $job): void
    {
        $lock = Cache::restoreLock($job->key.':lock', $job->owner);
        if (! $lock->isOwnedByCurrentProcess()) {
            return;
        }
        $processed = 0;
        $state = 'failed';
        try {
            $account = InstagramAccount::findOrFail($job->accountId);
            $this->checkConnection($account, $job);
            Cache::put($job->key, ['state' => 'running', 'processed' => 0], 1200);
            $posts = [];
            $albums = [];
            $token = $account->access_token;
            // Do not hold database locks across network calls. Commit only after every page succeeds.
            foreach ($this->client->mediaPages($account) as $page) {
                $normalized = array_map(fn ($row) => $this->normalizer->normalize($row, $token), $page);
                $known = $job->incremental ? $account->media()->whereIn('media_id', array_column($normalized, 'media_id'))->pluck('media_id')->flip() : collect();
                foreach ($normalized as $post) {
                    $id = $post['media_id'];
                    if ($known->has($id) || isset($posts[$id]) || $post['media_product_type'] === 'STORY') {
                        continue;
                    }
                    if ($post['kind'] === 'carousel') {
                        foreach ($this->client->mediaPages($account, $id) as $children) {
                            foreach ($children as $child) {
                                $asset = $this->normalizer->normalize($child, $token, true);
                                $albums[$id][$asset['media_id']] = $asset;
                            }
                        }
                    }
                    $posts[$id] = $post;
                    $processed++;
                }
                Cache::put($job->key, ['state' => 'running', 'processed' => $processed], 1200);
            }
            DB::transaction(function () use ($job, $posts, $albums, $lock) {
                $account = InstagramAccount::lockForUpdate()->findOrFail($job->accountId);
                $this->checkConnection($account, $job);
                if (! $lock->isOwnedByCurrentProcess()) {
                    throw new RuntimeException;
                }
                $now = now();
                $scope = ['instagram_account_id' => $account->id, 'instagram_user_id' => $account->instagram_user_id, 'provider' => $account->provider];
                foreach (array_chunk($posts, 50) as $chunk) {
                    InstagramMedia::upsert(array_map(fn ($post) => $post + $scope + ['synced_at' => $now], $chunk), [...array_keys($scope), 'media_id']);
                }
                $parents = $account->media()->whereIn('media_id', array_map('strval', array_keys($albums)))->pluck('id', 'media_id');
                foreach ($albums as $id => $children) {
                    $rows = [];
                    foreach (array_values($children) as $position => $child) {
                        $rows[] = $child + ['instagram_media_id' => $parents[$id], 'position' => $position, 'synced_at' => $now];
                    }
                    InstagramMediaChild::upsert($rows, ['instagram_media_id', 'media_id']);
                }
                $account->media_synced_at = $now;
                $account->saveOrFail();
            });
            $state = 'success';
        } catch (VerificationFailed $e) {
            $state = match ($e->reason) {
                'token_expired' => 'expired',
                'token_rejected', 'permission_denied' => 'revoked',
                default => 'failed',
            };
            if (in_array($state, ['expired', 'revoked'], true)) {
                InstagramAccount::whereKey($account->id)->where('access_token', $account->getRawOriginal('access_token'))->update(['status' => $state]);
            }
        } catch (HttpException $e) {
            $state = isset($e->getHeaders()['Retry-After']) ? 'rate_limited' : 'failed';
        } catch (Throwable) {
            // Provider details and request parameters must never reach logs or the failed job payload.
            $state = 'failed';
        } finally {
            if ($lock->isOwnedByCurrentProcess()) {
                Cache::put($job->key, compact('state', 'processed'), 3600);
                $lock->release();
            }
        }
    }

    private function checkConnection(InstagramAccount $account, SyncInstagramMedia $job): void
    {
        if ($this->key($account) !== $job->key || $account->connectionStatus() !== 'connected') {
            throw new RuntimeException;
        }
    }
}
