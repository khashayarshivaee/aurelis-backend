<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InstagramCapabilities
{
    private const PERMISSIONS = [
        'profile' => 'instagram_basic', 'media' => 'instagram_basic', 'publishing' => 'instagram_content_publish',
        'inbox' => 'instagram_manage_messages', 'comments' => 'instagram_manage_comments', 'analytics' => 'instagram_manage_insights',
    ];

    public function __construct(private MetaClient $client) {}

    public static function states(?InstagramAccount $a): array
    {
        $states = array_fill_keys(array_keys(self::PERMISSIONS), 'authentication_required');
        if ($a?->connectionStatus() === 'connected') {
            if ($a->unified_login) {
                $states = ($a->connection_snapshot['features'] ?? []) + $states;
            } else {
                $states = array_fill_keys(array_keys(self::PERMISSIONS), 'unverified');
                $states['profile'] = 'available';
                if ($a->provider === 'instagram') {
                    $states['inbox'] = 'unsupported';
                } else {
                    $states['publishing'] = $a->getRawOriginal('publishing_token') ? 'granted' : 'missing_permission';
                }
            }
        }
        if ($a && ! $a->unified_login && $a->inboxReady() && $a->inbox_provider === 'unified') {
            $states['inbox'] = $a->inbox_access_failed ? 'authentication_required' : 'available';
        }

        return $states + ['webhooks' => 'not_configured'];
    }

    public static function allows(InstagramAccount $a, string $feature): bool
    {
        return ! $a->unified_login || in_array(self::states($a)[$feature] ?? null, ['available', 'granted'], true);
    }

    private function grants(#[SensitiveParameter] string $token): array
    {
        $query = ['fields' => 'permission,status', 'limit' => 100];
        $grants = $seen = [];
        do {
            $result = $this->client->listProbe('me/permissions', $token, $query);
            foreach ($result['data'] as $row) {
                if (! is_string($row['permission'] ?? null) || ! is_string($row['status'] ?? null)) {
                    throw new HttpException(502, 'Invalid permission response.');
                }
                if ($row['status'] === 'granted' && in_array($row['permission'], self::PERMISSIONS, true)) {
                    $grants[$row['permission']] = true;
                }
            }
            $paging = $result['paging'] ?? [];
            if (! is_array($paging) || ((! empty($result['has_more']) || ! empty($result['has_next_page'])) && ! isset($paging['next']))) {
                throw new HttpException(502, 'Incomplete permissions.');
            }
            if (! array_key_exists('next', $paging)) {
                if (! empty($paging['has_more']) || ! empty($paging['has_next_page'])) {
                    throw new HttpException(502, 'Incomplete permissions.');
                }

                return array_keys($grants);
            }
            $cursor = $paging['cursors']['after'] ?? null;
            if (! is_string($paging['next']) || ! str_starts_with($paging['next'], 'https://graph.facebook.com/') || ! is_string($cursor) || ! preg_match('~\A[A-Za-z0-9_+./=-]{1,2048}\z~D', $cursor) || isset($seen[$cursor]) || str_contains($cursor, $token) || count($seen) >= 20) {
                throw new HttpException(502, 'Invalid permission pagination.');
            }
            $seen[$cursor] = true;
            $query['after'] = $cursor;
        } while (true);
    }

    public function inspect(string $id, #[SensitiveParameter] string $token): array
    {
        $profile = $this->client->profile($id, $token, true, true);
        $permissions = $this->grants($token);
        if (! in_array('instagram_basic', $permissions, true)) {
            throw new VerificationFailed('missing_basic', 'Grant Instagram profile access.');
        }
        $features = ['profile' => 'available', 'webhooks' => 'not_configured'];
        $probes = [
            'media' => ['media', ['fields' => 'id', 'limit' => 1]],
            'inbox' => ['conversations', ['platform' => 'instagram', 'fields' => 'id', 'limit' => 1]],
            'analytics' => ['insights', ['metric' => 'reach', 'period' => 'day']],
        ];
        foreach (self::PERMISSIONS as $feature => $permission) {
            if ($feature === 'profile') {
                continue;
            }
            if (! in_array($permission, $permissions, true)) {
                $features[$feature] = 'missing_permission';
            } elseif (! isset($probes[$feature])) {
                $features[$feature] = 'granted';
            } else {
                [$edge,$params] = $probes[$feature];
                try {
                    $this->client->listProbe($id.'/'.$edge, $token, $params);
                    $features[$feature] = 'available';
                } catch (VerificationFailed $e) {
                    if (in_array($e->reason, ['token_expired', 'token_rejected'], true)) {
                        throw $e;
                    }
                    $features[$feature] = $e->reason === 'permission_denied' ? 'missing_permission' : ($e->providerCode === 100 ? 'unsupported' : 'unverified');
                } catch (HttpException $e) {
                    $features[$feature] = isset($e->getHeaders()['Retry-After']) ? 'rate_limited' : ($e->getHeaders()['X-Instagram-Failure'] ?? 'temporary');
                }
            }
        }

        return compact('profile', 'permissions', 'features');
    }

    public static function failure(InstagramAccount $a, string $feature, string $reason): void
    {
        if (! $a->unified_login || ! in_array($reason, ['token_expired', 'token_rejected', 'permission_denied', 'account_mismatch', 'id_mismatch', 'missing_basic'], true)) {
            return;
        }
        DB::transaction(function () use ($a, $feature, $reason) {
            $current = InstagramAccount::lockForUpdate()->find($a->id);
            if (! $current || InstagramCredentials::generation($current) !== InstagramCredentials::generation($a)) {
                return;
            }
            if ($reason === 'permission_denied' && $feature !== 'profile') {
                $snapshot = $current->connection_snapshot;
                $snapshot['features'][$feature] = 'missing_permission';
                $current->connection_snapshot = $snapshot;
            } else {
                $current->status = $reason === 'token_expired' ? 'expired' : 'revoked';
            }
            $current->saveOrFail();
        });
    }
}
