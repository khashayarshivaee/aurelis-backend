<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InstagramCredentials
{
    public static function facebookGraph(InstagramAccount $a): bool
    {
        return $a->unified_login || $a->provider === 'facebook';
    }

    public static function dedicated(InstagramAccount $a): bool
    {
        return $a->unified_login || $a->inbox_provider === 'unified';
    }

    // The existing encrypted Inbox column becomes authoritative in place.
    public static function token(InstagramAccount $a, string $feature): string
    {
        $dedicatedInbox = $feature === 'inbox' && self::dedicated($a);
        $independent = $dedicatedInbox && ! $a->unified_login && $a->status !== 'disconnected';
        if ((! $independent && $a->connectionStatus() !== 'connected') || (($a->unified_login || $dedicatedInbox) && $a->inbox_token_expires_at?->isPast())) {
            throw new VerificationFailed('token_rejected', 'Reconnect Instagram.');
        }
        if ($a->unified_login && ! InstagramCapabilities::allows($a, $feature)) {
            throw new VerificationFailed('permission_denied', 'Verify Instagram feature access.');
        }
        $token = match (true) {
            $a->unified_login || $dedicatedInbox => $a->inbox_access_token,
            $feature === 'publishing' && $a->provider === 'facebook' => $a->publishing_token,
            default => $a->access_token,
        };
        if (! $token) {
            throw new VerificationFailed('token_rejected', 'Credential unavailable.');
        }

        return $token;
    }

    public static function ensureCurrent(InstagramAccount $a): void
    {
        $fresh = $a->fresh();
        if (! $fresh || self::generation($a) !== self::generation($fresh) || $fresh->connectionStatus() !== 'connected') {
            throw new HttpException(422, 'The Instagram connection changed.');
        }
    }

    public static function generation(InstagramAccount $a): string
    {
        return hash('sha256', implode(':', [$a->inboxScope(), $a->connection_epoch, (int) $a->unified_login, $a->getRawOriginal($a->unified_login ? 'inbox_access_token' : 'access_token')]));
    }
}
