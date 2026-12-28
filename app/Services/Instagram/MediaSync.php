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
        return 'ig-media:'.$account->id.':'.hash('sha256', $account->provider.':'.$account->instagram_user_id.':'.InstagramCredentials::generation($account));
    }

    public function status(?InstagramAccount $account): array
    {
        $state = $account ? Cache::get($this->key($account), []) : [];

        return $state + ['state' => 'idle', 'processed' => 0, 'connection' => $account?->connectionStatus() ?? 'disconnected',
            'refresh_allowed' => $account && InstagramCapabilities::allows($account, 'media'), 'total' => $account?->activeMedia()->count() ?? 0, 'last_synced_at' => $account?->media_synced_at?->toISOString()];
    }

    public function start(InstagramAccount $account, bool $incremental = false, bool $automatic = false): void
    {
        abort_unless(InstagramCapabilities::allows($account, 'media'), 409, 'Verify Instagram media access.');
        $key = $this->key($account);
        $lock = Cache::lock($key.':lock', 1200);
        if (! $lock->get()) {
            throw new HttpException(409, 'Content synchronization is already running.');
        }
        try {
            Cache::put($key, ['state' => 'queued'], 1200);
            Bus::dispatch(new SyncInstagramMedia($account->id, $key, $lock->owner(), $incremental, $automatic));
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
            $complete = true;
            $albums = [];
            $token = InstagramCredentials::token($account, 'media');
            // Do not hold database locks across network calls. Commit only after every page succeeds.
            foreach ($this->client->mediaPages($account, automatic: $job->automatic) as $page) {
                $normalized = array_map(fn ($row) => $this->normalizer->normalize($row, $token), $page);
                $known = $job->incremental ? $account->activeMedia()->whereIn('media_id', array_column($normalized, 'media_id'))->pluck('media_id')->flip() : collect();
                foreach ($normalized as $post) {
                    $id = $post['media_id'];
                    if (isset($posts[$id]) || $post['kind'] === null || $post['media_product_type'] === 'STORY') {
                        $complete = false;
                    }
                    if ($known->has($id) || isset($posts[$id]) || $post['media_product_type'] === 'STORY') {
                        continue;
                    }
                    if ($post['kind'] === 'carousel') {
                        foreach ($this->client->mediaPages($account, $id, $job->automatic) as $children) {
                            foreach ($children as $child) {
                                $asset = $this->normalizer->normalize($child, $token, true);
                                if (! $asset['media_type'] || isset($albums[$id][$asset['media_id']])) {
                                    $complete = false;
                                }
                                $albums[$id][$asset['media_id']] = $asset;
                            }
                        }
                        if (count($albums[$id] ?? []) < 2) {
                            $complete = false;
                        }
                    }
                    $posts[$id] = $post;
                    $processed++;
                }
                Cache::put($job->key, ['state' => 'running', 'processed' => $processed], 1200);
                if ($job->automatic && $job->incremental && $page && $known->count() === count($page)) {
                    break;
                }
            }
            // Only a full traversal can produce absence evidence. Confirm it independently
            // against the same live identity, even when the feed appears completely empty.
            $missing = [];
            if (! $job->incremental) {
                $local = $account->activeMedia()->pluck('id', 'media_id')->all();
                $missing = array_values(array_diff_key($local, $posts));
                if ($missing) {
                    if (! $complete) {
                        throw new RuntimeException;
                    }
                    $this->checkConnection($account, $job);
                    $this->client->confirmMediaCount($account, count($posts));
                }
            }

            DB::transaction(function () use ($job, $posts, $albums, $missing, $lock) {
                $account = InstagramAccount::lockForUpdate()->findOrFail($job->accountId);
                $this->checkConnection($account, $job);
                if (! $lock->isOwnedByCurrentProcess()) {
                    throw new RuntimeException;
                }
                $now = now();
                $scope = ['instagram_account_id' => $account->id, 'instagram_user_id' => $account->instagram_user_id, 'provider' => $account->provider];
                foreach (array_chunk($posts, 50) as $chunk) {
                    if ($account->unified_login) {
                        $existing = $account->media()->whereIn('media_id', array_column($chunk, 'media_id'))->get()->keyBy('media_id');
                        foreach ($chunk as $index => $post) {
                            $chunk[$index] = $this->preserveFields($post, $existing->get($post['media_id']));
                        }
                    }
                    InstagramMedia::upsert(array_map(fn ($post) => $post + $scope + ['synced_at' => $now, 'unavailable_at' => null], $chunk), [...array_keys($scope), 'media_id']);
                }
                $parents = $account->activeMedia()->whereIn('media_id', array_map('strval', array_keys($albums)))->pluck('id', 'media_id');
                foreach ($albums as $id => $children) {
                    $rows = [];
                    $existing = $account->unified_login ? InstagramMediaChild::where('instagram_media_id', $parents[$id])->get()->keyBy('media_id') : collect();
                    foreach (array_values($children) as $position => $child) {
                        $rows[] = $this->preserveFields($child, $existing->get($child['media_id'])) + ['instagram_media_id' => $parents[$id], 'position' => $position, 'synced_at' => $now];
                    }
                    InstagramMediaChild::upsert($rows, ['instagram_media_id', 'media_id']);
                }
                foreach (array_chunk($missing, 500) as $ids) {
                    $account->activeMedia()->whereKey($ids)->update(['unavailable_at' => $now]);
                }
                if (! $lock->isOwnedByCurrentProcess()) {
                    throw new RuntimeException;
                }
                $account->media_synced_at = $now;
                $account->saveOrFail();
            });
            $state = 'success';
        } catch (VerificationFailed $e) {
            InstagramCapabilities::failure($account, 'media', $e->reason);
            $state = match ($e->reason) {
                'token_expired' => 'expired',
                'token_rejected' => 'revoked','permission_denied' => $account->unified_login ? 'failed' : 'revoked',
                default => 'failed',
            };
            if (! $account->unified_login && in_array($state, ['expired', 'revoked'], true)) {
                InstagramAccount::whereKey($account->id)->where('unified_login', false)->where('access_token', $account->getRawOriginal('access_token'))->update(['status' => $state]);
            }
        } catch (HttpException $e) {
            $state = isset($account) && AutomaticSync::throttle($account, $e) ? 'rate_limited' : 'failed';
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

    private function preserveFields(array $incoming, InstagramMedia|InstagramMediaChild|null $existing): array
    {
        if ($existing) {
            foreach ($incoming as $field => $value) {
                if ($value === null || $value === '') {
                    $incoming[$field] = $existing->getRawOriginal($field);
                }
            }
            if ($existing instanceof InstagramMedia && $existing->kind === 'reel' && $incoming['media_type'] === 'VIDEO' && $incoming['media_product_type'] === 'REELS') {
                $incoming['kind'] = 'reel';
            }
        }

        return $incoming;
    }

    private function checkConnection(InstagramAccount $account, SyncInstagramMedia $job): void
    {
        if ($this->key($account) !== $job->key || $account->connectionStatus() !== 'connected'
            || ($job->automatic && ! AutomaticSync::eligible($account, 'media'))) {
            throw new RuntimeException;
        }
    }
}
