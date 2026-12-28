<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class AutomaticSync
{
    public function __construct(private MediaSync $media, private AnalyticsSync $analytics) {}

    public function dispatch(string $mode): void
    {
        if (! config('services.instagram.sync.enabled')) {
            return;
        }

        InstagramAccount::where('status', 'connected')->eachById(function (InstagramAccount $account) use ($mode) {
            $feature = in_array($mode, ['full', 'incremental'], true) ? 'media' : 'analytics';
            try {
                if (! self::eligible($account, $feature)) {
                    return;
                }
                if ($feature === 'media') {
                    $this->media->start($account, $mode === 'incremental', automatic: true);
                } else {
                    $this->analytics->start($account, today('UTC')->subDays(7)->toDateString(), today('UTC')->subDay()->toDateString(), $mode);
                }
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 409) {
                    report($e);
                }
            } catch (Throwable) {
                report(new HttpException(503, 'Unable to schedule Instagram synchronization.'));
            }
        });
    }

    public static function eligible(InstagramAccount $account, string $feature): bool
    {
        return config('services.instagram.sync.enabled')
            && $account->connectionStatus() === 'connected'
            && InstagramCapabilities::allows($account, $feature)
            && $account->getRawOriginal($account->unified_login ? 'inbox_access_token' : 'access_token')
            && ! Cache::has(self::cooldownKey($account));
    }

    private static function cooldownKey(InstagramAccount $account): string
    {
        return 'ig-sync:cooldown:'.InstagramCredentials::generation($account);
    }

    public static function throttle(InstagramAccount $account, HttpException $error): bool
    {
        $wait = $error->getHeaders()['Retry-After'] ?? null;
        if ($wait === null) {
            return false;
        }
        Cache::put(self::cooldownKey($account), true, max(60, (int) $wait));

        return true;
    }
}
