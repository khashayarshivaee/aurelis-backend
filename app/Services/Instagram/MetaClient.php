<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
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
        $host = match ($account->provider) {
            'facebook' => 'graph.facebook.com','instagram' => 'graph.instagram.com'
        };
        if (! preg_match('~^(?:me|[1-9][0-9]{0,31})(?:/(?:media|media_publish|content_publishing_limit))?$~D', $path)) {
            throw new HttpException(422, 'Invalid publishing target.');
        }

        // The publishing endpoint references require the Facebook User credential.
        $credential = $account->provider === 'facebook' ? $account->publishing_token : $account->access_token;
        abort_unless($credential, 422, 'Reconnect with publishing access.');

        return $this->request($host, $path, $credential, $params, str_ends_with($path, '/media') || str_ends_with($path, '/media_publish'));
    }

    private function request(string $host, string $path, #[SensitiveParameter] string $token, #[SensitiveParameter] array $query, bool $post = false): array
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
        } catch (Throwable) {
            // Do not propagate an HTTP exception with credentials or provider diagnostics.
            throw new HttpException(503, 'Instagram verification is temporarily unavailable.');
        }

        // Never forward Meta's free-text messages, request details or token-bearing responses.
        $code = $response->json('error.code');
        $code = is_int($code) ? $code : null;
        if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 80002], true)) {
            throw new HttpException(503, 'Instagram is limiting requests. Try again later.', headers: ['Retry-After' => '60']);
        }
        if (in_array($response->status(), [400, 401, 403], true)) {
            throw match (true) {
                $code === 190 && $response->json('error.error_subcode') === 463 => new VerificationFailed('token_expired', 'The Instagram token has expired.', $code),
                in_array($code, [102, 190], true) => new VerificationFailed('token_rejected', 'Instagram rejected the access token.', $code),
                $code === 10 || ($code >= 200 && $code < 300) => new VerificationFailed('permission_denied', 'Instagram denied access to the profile.', $code),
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

        return $data;
    }

    /** @return \Generator<int, array> */
    public function mediaPages(InstagramAccount $account, ?string $album = null): \Generator
    {
        if (! in_array($account->provider, ['facebook', 'instagram'], true)) {
            throw new HttpException(422, 'Unknown Instagram login method.');
        }
        $facebook = $account->provider === 'facebook';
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
        do {
            $result = $this->request($facebook ? 'graph.facebook.com' : 'graph.instagram.com', $path, $account->access_token, $query);
            if (! is_array($result['data'] ?? null) || ! array_is_list($result['data'])) {
                throw new HttpException(502, 'Invalid media response.');
            }
            yield $result['data'];
            if (empty($result['paging']['next'])) {
                return;
            }
            $cursor = $result['paging']['cursors']['after'] ?? null;
            if (! is_string($cursor) || ! preg_match('/^[a-zA-Z0-9._~+\/=-]{1,2048}$/D', $cursor)
                || str_contains($cursor, '..') || isset($seen[$cursor]) || str_contains($cursor, $account->access_token)) {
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
        $host = match ($account->provider) {
            'instagram' => 'graph.instagram.com',
            'facebook' => 'graph.facebook.com',
            default => throw new HttpException(422, 'Invalid provider.'),
        };
        // Queries cover one bounded window. Meta's previous/next URLs often refer to adjacent windows.
        $result = $this->request($host, $id.'/insights', $account->access_token, $query);
        if (! is_array($result['data'] ?? null) || ! array_is_list($result['data'])) {
            throw new HttpException(502, 'Invalid Insights response.');
        }

        return $result['data'];
    }

    public function profile(string $userId, #[SensitiveParameter] string $token, bool $facebook): array
    {
        $fields = 'id,username,biography,profile_picture_url,followers_count,follows_count,media_count';
        $data = $facebook
            ? $this->facebook($userId, $token, ['fields' => $fields])
            : $this->request('graph.instagram.com', 'me', $token, ['fields' => 'user_id,'.$fields]);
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

        return $profile;
    }
}
