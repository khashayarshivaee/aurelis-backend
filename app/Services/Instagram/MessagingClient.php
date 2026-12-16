<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class MessagingClient
{
    public function verify(InstagramAccount $a): void
    {
        $page = $this->get($a, 'me', ['fields' => 'id,instagram_business_account']);
        if (($page['id'] ?? null) !== $a->facebook_page_id || ($page['instagram_business_account']['id'] ?? null) !== $a->instagram_user_id) {
            throw new RuntimeException('account_changed');
        }
    }

    public function conversations(InstagramAccount $a, ?string $after): array
    {
        return $this->page($a, $a->facebook_page_id.'/conversations', ['platform' => 'instagram', 'fields' => 'id,updated_time,participants', 'limit' => 5], $after);
    }

    public function conversation(InstagramAccount $a, string $id): array
    {
        $row = $this->get($a, self::identifier($id), ['fields' => 'id,updated_time,participants']);
        if (($row['id'] ?? null) !== $id) {
            throw new RuntimeException('account_changed');
        }

        return $row;
    }

    public function messages(InstagramAccount $a, string $id): array
    {
        // Instagram only supplies message details for the most recent 20 IDs.
        $rows = [];
        $seen = [];
        $after = null;
        do {
            [$items,$after] = $this->page($a, self::identifier($id).'/messages', ['fields' => 'id,created_time,from,to,message,attachments', 'limit' => 20 - count($rows)], $after);
            foreach ($items as $item) {
                $key = self::identifier($item['id'] ?? null);
                if (isset($rows[$key])) {
                    throw new RuntimeException('invalid_page');
                }
                $rows[$key] = $item;
                if (count($rows) === 20) {
                    break;
                }
            }
            if ($after !== null && (! $items || isset($seen[$after]))) {
                throw new RuntimeException('invalid_page');
            }
            if ($after !== null) {
                $seen[$after] = true;
            }
        } while ($after !== null && count($rows) < 20);

        return array_reverse(array_values($rows));
    }

    public function profile(InstagramAccount $a, string $participant): array
    {
        try {
            $profile = $this->get($a, self::identifier($participant), ['fields' => 'username,name,profile_pic']);
        } catch (VerificationFailed $e) {
            // Participant consent applies only to optional profile enrichment.
            if (($e->reason === 'permission_denied' && $e->providerCode === 230)
                || ($e->reason === 'provider_rejected' && $e->providerCode === 100)) {
                return [];
            }
            throw $e;
        }
        if ($profile === []) {
            return [];
        }
        if (($profile['id'] ?? null) !== $participant) {
            throw new RuntimeException('account_changed');
        }

        return $profile;
    }

    public static function identifier(mixed $id): string
    {
        if (! is_string($id) || ! preg_match('~\A[A-Za-z0-9_+=:.-]{1,2048}\z~D', $id) || str_contains($id, '..') || $id === '.') {
            throw new RuntimeException('invalid_identifier');
        }

        return $id;
    }

    private function page(InstagramAccount $a, string $path, array $params, ?string $after): array
    {
        if ($after !== null) {
            $params['after'] = $after;
        }
        $result = $this->get($a, $path, $params);
        $data = $result['data'] ?? null;
        $paging = $result['paging'] ?? [];
        if (! is_array($data) || ! array_is_list($data) || ! is_array($paging)) {
            throw new RuntimeException('invalid_page');
        }
        if (! array_key_exists('next', $paging)) {
            if (! empty($paging['has_next_page']) || ! empty($paging['has_more']) || ! empty($result['has_more'])) {
                throw new RuntimeException('invalid_page');
            }

            return [$data, null];
        }
        $next = $paging['next'];
        $cursor = $paging['cursors']['after'] ?? null;
        // Ignore every provider URL parameter, including embedded credentials.
        if (! is_string($next) || ! str_starts_with($next, 'https://graph.facebook.com/') || ! is_string($cursor)
            || ! preg_match('~\A[A-Za-z0-9_+./=-]{1,2048}\z~D', $cursor) || str_contains($cursor, $a->access_token) || $cursor === $after) {
            throw new RuntimeException('invalid_page');
        }

        return [$data, $cursor];
    }

    private function get(InstagramAccount $a, string $path, array $params): array
    {
        $token = $a->access_token;
        if (! $token || $a->provider !== 'facebook' || $a->connectionStatus() !== 'connected' || config('services.instagram.version') !== 'v24.0'
            || ! preg_match('/^[1-9]\d{0,31}$/D', $a->facebook_page_id ?? '')) {
            throw new RuntimeException('disconnected');
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if ($attempt) {
                usleep(250000);
            }
            try {
                $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                    ->withOptions(config('services.instagram.inbox_ipv4') ? ['force_ip_resolve' => 'v4'] : [])
                    ->connectTimeout(max(1, config('services.instagram.connect_timeout')))
                    ->timeout(max(1, config('services.instagram.inbox_timeout')))
                    ->get('https://graph.facebook.com/v24.0/'.$path, $params);
            } catch (ConnectionException) {
                continue;
            } catch (Throwable) {
                throw new RuntimeException('unavailable');
            }
            $code = $response->json('error.code');
            if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 80002], true)) {
                throw new VerificationFailed('rate_limited', 'Messaging rate limit reached.');
            }
            if ($response->serverError()) {
                continue;
            }
            $data = $response->json();
            if (! $response->ok() || isset($data['error'])) {
                $reason = match (true) {
                    $code === 190 || $code === 102 || $response->status() === 401 => 'token_rejected',
                    $code === 10 || ($code >= 200 && $code < 300) || $response->status() === 403 => 'permission_denied',
                    default => 'provider_rejected'
                };
                throw new VerificationFailed($reason, 'Messaging access unavailable.', is_int($code) ? $code : null);
            }
            if (! is_array($data) || isset($data['errors']) || ! empty($data['partial']) || ! empty($data['is_partial']) || isset($data['data']) && ! is_array($response->object()->data ?? null)) {
                throw new RuntimeException('incomplete');
            }

            return $data;
        }
        throw new RuntimeException('unavailable');
    }
}
