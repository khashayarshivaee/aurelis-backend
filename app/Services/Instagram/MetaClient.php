<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class MetaClient
{
    public function facebook(string $path, #[SensitiveParameter] string $token, array $query = []): array
    {
        return $this->request('graph.facebook.com', $path, $token, $query);
    }

    public function publishing(InstagramAccount $account, string $path, #[SensitiveParameter] array $params): array
    {
        $host = InstagramCredentials::facebookGraph($account) ? 'graph.facebook.com' : 'graph.instagram.com';
        if (! preg_match('~^(?:me|[1-9][0-9]{0,31})(?:/(?:media|media_publish|content_publishing_limit))?$~D', $path)) {
            throw new HttpException(422, 'Invalid publishing target.');
        }

        try {
            InstagramCredentials::ensureCurrent($account);
            $credential = InstagramCredentials::token($account, 'publishing');

            return $this->request($host, $path, $credential, $params, str_ends_with($path, '/media') || str_ends_with($path, '/media_publish'));
        } catch (VerificationFailed $e) {
            if ($e->reason !== 'permission_denied' || str_ends_with($path, '/content_publishing_limit')) {
                InstagramCapabilities::failure($account, 'publishing', $e->reason);
            }
            throw $e;
        }
    }

    public function listProbe(string $path, #[SensitiveParameter] string $token, array $query): array
    {
        $result = $this->request('graph.facebook.com', $path, $token, $query, inventory: true);
        if (! is_array($result['data'] ?? null) || ! array_is_list($result['data'])) {
            throw new HttpException(502, 'Invalid capability response.');
        }

        return $result;
    }

    private function request(string $host, string $path, #[SensitiveParameter] string $token, #[SensitiveParameter] array $query, bool $post = false, bool $inventory = false): array
    {
        $version = config('services.instagram.version');
        if (! is_string($version) || ! preg_match('/^v[0-9]+\.[0-9]+$/D', $version)) {
            throw new HttpException(503, 'Instagram verification is not configured.');
        }

        try {
            $request = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(max(1, config('services.instagram.connect_timeout')))
                ->timeout(str_ends_with($path, '/insights') ? min(30, max(1, config('services.instagram.timeout'))) : max(1, config('services.instagram.timeout')));
            $url = "https://{$host}/{$version}/{$path}";
            $response = $post ? $request->asForm()->post($url, $query) : $request->get($url, $query);
        } catch (ConnectionException) {
            throw new HttpException(503, 'Instagram network connection failed.', headers: ['X-Instagram-Failure' => 'network']);
        } catch (Throwable) {
            // Do not propagate an HTTP exception with credentials or provider diagnostics.
            throw new HttpException(503, 'Instagram verification is temporarily unavailable.');
        }

        // Never forward Meta's free-text messages, request details or token-bearing responses.
        $code = $response->json('error.code');
        $code = is_int($code) ? $code : null;
        if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 80002], true)) {
            throw new HttpException(503, 'Instagram is limiting requests. Try again later.', headers: ['Retry-After' => (string) max(60, (int) $response->header('Retry-After'))]);
        }
        if (in_array($response->status(), [400, 401, 403], true) || ($response->successful() && $response->json('error') !== null)) {
            throw match (true) {
                $code === 190 && $response->json('error.error_subcode') === 463 => new VerificationFailed('token_expired', 'The Instagram token has expired.', $code),
                in_array($code, [102, 190], true) || $response->status() === 401 => new VerificationFailed('token_rejected', 'Instagram rejected the access token.', $code),
                $code === 10 || ($code >= 200 && $code < 300) || $response->status() === 403 => new VerificationFailed('permission_denied', 'Instagram denied access to the profile.', $code),
                default => new VerificationFailed('provider_rejected', 'Instagram could not verify these credentials.', $code),
            };
        }
        if (! $response->successful()) {
            throw new HttpException(503, 'Instagram verification is temporarily unavailable.');
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new HttpException(502, 'Invalid Meta response.');
        }

        if ($inventory) {
            if ($response->status() !== 200 || array_key_exists('error', $data) || ! empty($data['errors'])
                || ! empty($data['partial']) || ! empty($data['is_partial']) || ! empty($data['paging']['partial'])) {
                throw new HttpException(502, 'Incomplete media response.');
            }
            // Associative JSON decoding alone cannot distinguish an empty object from a list.
            if (array_key_exists('data', $data) && ! is_array($response->object()->data ?? null)) {
                throw new HttpException(502, 'Invalid media list.');
            }
        }

        return $data;
    }

    public function confirmMediaCount(InstagramAccount $account, int $count): void
    {
        $facebook = InstagramCredentials::facebookGraph($account);
        $field = $facebook ? 'id' : 'user_id';
        InstagramCredentials::ensureCurrent($account);
        $profile = $this->request($facebook ? 'graph.facebook.com' : 'graph.instagram.com', $facebook ? $account->instagram_user_id : 'me', InstagramCredentials::token($account, 'media'), ['fields' => $field.',media_count'], inventory: true);
        if ((string) ($profile[$field] ?? '') !== $account->instagram_user_id || ($profile['media_count'] ?? null) !== $count) {
            throw new HttpException(502, 'Unable to confirm complete media inventory.');
        }
    }

    /** @return \Generator<int, array> */
    public function mediaPages(InstagramAccount $account, ?string $album = null, bool $automatic = false): \Generator
    {
        if (! in_array($account->provider, ['facebook', 'instagram'], true)) {
            throw new HttpException(422, 'Unknown Instagram login method.');
        }
        $facebook = InstagramCredentials::facebookGraph($account);
        $id = $album ?? $account->instagram_user_id;
        if (! preg_match('/^[1-9][0-9]{0,31}$/D', $id)) {
            throw new HttpException(502, 'Invalid media identity.');
        }
        $path = $album !== null ? "$id/children" : ($facebook ? "$id/media" : 'me/media');
        $fields = 'id,media_type,media_url,thumbnail_url';
        if ($album === null) {
            $fields .= ',media_product_type,caption,permalink,timestamp,like_count,comments_count';
        }
        $query = ['fields' => $fields, 'limit' => 50];
        $seen = [];
        $expected = null;
        $received = 0;
        do {
            InstagramCredentials::ensureCurrent($account);
            if ($automatic && ! AutomaticSync::eligible($account, 'media')) {
                throw new HttpException(422, 'Instagram media synchronization is paused.');
            }
            $result = $this->request($facebook ? 'graph.facebook.com' : 'graph.instagram.com', $path, InstagramCredentials::token($account, 'media'), $query, inventory: true);
            if (! is_array($result['data'] ?? null) || ! array_is_list($result['data'])) {
                throw new HttpException(502, 'Invalid media response.');
            }
            $paging = array_key_exists('paging', $result) ? $result['paging'] : [];
            if (! is_array($paging) || ($paging && array_is_list($paging))
                || (array_key_exists('cursors', $paging) && ! is_array($paging['cursors']))) {
                throw new HttpException(502, 'Invalid media pagination.');
            }
            if (isset($result['summary']['total_count'])) {
                $total = $result['summary']['total_count'];
                if (! is_int($total) || $total < 0 || ($expected !== null && $expected !== $total)) {
                    throw new HttpException(502, 'Invalid media total.');
                }
                $expected = $total;
            }
            $received += count($result['data']);
            yield $result['data'];
            if (! array_key_exists('next', $paging)) {
                if (($expected !== null && $received !== $expected) || ! empty($paging['has_next_page']) || ! empty($paging['has_more']) || ! empty($result['has_more']) || ! empty($result['has_next_page'])) {
                    throw new HttpException(502, 'Incomplete media inventory.');
                }

                return;
            }
            if (! is_string($paging['next']) || trim($paging['next']) === '') {
                throw new HttpException(502, 'Invalid media pagination.');
            }
            $cursor = $paging['cursors']['after'] ?? null;
            if (! is_string($cursor) || ! preg_match('/^[a-zA-Z0-9._~+\/=-]{1,2048}$/D', $cursor)
                || str_contains($cursor, '..') || isset($seen[$cursor]) || str_contains($cursor, InstagramCredentials::token($account, 'media'))) {
                throw new HttpException(502, 'Invalid media cursor.');
            }
            $seen[$cursor] = true;
            $query['after'] = $cursor;
        } while (true);
    }

    public function insights(InstagramAccount $account, string $id, array $query): array
    {
        if (! preg_match('/^[1-9][0-9]{0,31}$/D', $id)) {
            throw new HttpException(422, 'Invalid Insights identifier.');
        }
        $host = InstagramCredentials::facebookGraph($account) ? 'graph.facebook.com' : 'graph.instagram.com';
        // Queries cover one bounded window. Meta's previous/next URLs often refer to adjacent windows.
        $result = $this->request($host, $id.'/insights', InstagramCredentials::token($account, 'analytics'), $query);
        if (! is_array($result['data'] ?? null) || ! array_is_list($result['data'])) {
            throw new HttpException(502, 'Invalid Insights response.');
        }

        return $result['data'];
    }

    public function profile(string $userId, #[SensitiveParameter] string $token, bool $facebook, bool $optional = false, ?\Closure $beforeFallback = null): array
    {
        $fields = 'id,username,biography,profile_picture_url,followers_count,follows_count,media_count';
        try {
            $data = $facebook
                ? $this->facebook($userId, $token, ['fields' => $fields])
                : $this->request('graph.instagram.com', 'me', $token, ['fields' => 'user_id,'.$fields]);
        } catch (VerificationFailed $e) {
            if (! $optional || $e->providerCode !== 100) {
                throw $e;
            }
            $beforeFallback?->__invoke();
            $data = $this->facebook($userId, $token, ['fields' => 'id,username']);
        }
        $id = $data[$facebook ? 'id' : 'user_id'] ?? null;
        $username = $data['username'] ?? null;
        if ((! is_string($id) && ! is_int($id)) || ! preg_match('/^[1-9][0-9]{0,31}$/D', (string) $id) || (string) $id === $token || ! is_string($username) || ! preg_match('/^[A-Za-z0-9._]{1,30}$/D', $username) || str_contains($username, $token)) {
            throw new HttpException(502, 'Invalid Instagram profile response.');
        }
        if ((string) $id !== $userId) {
            $scoped = $data['id'] ?? null;
            $isScoped = (is_string($scoped) || is_int($scoped)) && (string) $scoped === $userId;
            throw new VerificationFailed(
                $isScoped ? 'scoped_id' : 'id_mismatch',
                'The supplied ID does not match the verified Instagram user ID.',
                profile: ['instagram_user_id' => (string) $id, 'username' => $username],
            );
        }

        $profile = ['username' => $username];
        foreach (['followers_count', 'follows_count', 'media_count'] as $field) {
            $value = $data[$field] ?? null;
            $profile[$field] = is_int($value) && $value >= 0 ? $value : null;
        }
        $bio = $data['biography'] ?? null;
        $profile['biography'] = is_string($bio) && ! str_contains($bio, $token) ? $bio : null;
        $url = $data['profile_picture_url'] ?? null;
        $profile['profile_picture_url'] = is_string($url) && ! str_contains($url, $token)
            && preg_match('~^https://[a-z0-9.-]+\.(?:cdninstagram\.com|fbcdn\.net)/~i', $url)
            && ! str_contains(strtolower(urldecode($url)), 'access_token') ? $url : null;

        return $optional ? array_filter($profile, fn ($value) => $value !== null && $value !== '') : $profile;
    }
}
