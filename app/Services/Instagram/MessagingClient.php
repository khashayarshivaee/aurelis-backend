<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class MessagingClient
{
    public const REPEATED_CURSOR = 1;

    private ?int $remaining = null;

    public function bounded(int $requests): self
    {
        $client = clone $this;
        $client->remaining = $requests;

        return $client;
    }

    public function verify(InstagramAccount $a): void
    {
        if (InstagramCredentials::dedicated($a)) {
            $profile = $this->get($a, self::identifier($a->instagram_user_id), ['fields' => 'id,username']);
            if (($profile['id'] ?? null) !== $a->instagram_user_id) {
                throw new VerificationFailed('account_mismatch', 'The Instagram account does not match.');
            }

            return;
        }
        $page = $this->get($a, 'me', ['fields' => 'id,instagram_business_account']);
        if (($page['id'] ?? null) !== $a->facebook_page_id || ($page['instagram_business_account']['id'] ?? null) !== $a->instagram_user_id) {
            throw new RuntimeException('account_changed');
        }
    }

    public function conversations(InstagramAccount $a, ?string $after, int $limit = 50): array
    {
        $id = InstagramCredentials::dedicated($a) ? $a->instagram_user_id : $a->facebook_page_id;

        return $this->page($a, self::identifier($id).'/conversations', ['platform' => 'instagram', 'fields' => 'id,updated_time,participants', 'limit' => $limit], $after);
    }

    public function participantConversation(InstagramAccount $a, string $peer): array
    {
        return $this->page($a, self::identifier($a->instagram_user_id).'/conversations', [
            'platform' => 'instagram', 'user_id' => self::identifier($peer), 'fields' => 'id,participants', 'limit' => 2,
        ], null);
    }

    public function conversation(InstagramAccount $a, string $id): array
    {
        $row = $this->get($a, self::identifier($id), ['fields' => 'id,updated_time,participants']);
        if (($row['id'] ?? null) !== $id) {
            throw new RuntimeException('account_changed');
        }

        return $row;
    }

    public function messagePage(InstagramAccount $a, string $id, ?string $after, int $limit): array
    {
        // Instagram only supplies message details for the most recent 20 IDs.
        $fields = 'id,created_time,from,to,message,attachments';
        if (InstagramCredentials::dedicated($a)) {
            $fields .= ',shares{name,link},story,is_unsupported';
        }

        return $this->page($a, self::identifier($id).'/messages', ['fields' => $fields, 'limit' => $limit], $after);
    }

    public function messages(InstagramAccount $a, string $id, callable $currentAccount): array
    {
        $rows = [];
        $seen = [];
        $after = null;
        do {
            if ($after !== null) {
                $a = $currentAccount();
            }
            $previousCount = count($rows);
            [$items,$after] = $this->messagePage($a, $id, $after, 20 - count($rows));
            foreach ($items as $item) {
                $key = self::identifier($item['id'] ?? null);
                $rows[$key] ??= $item;
                if (count($rows) === 20) {
                    break;
                }
            }
            if ($after !== null && (count($rows) === $previousCount || isset($seen[$after]))) {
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
            if (! preg_match('~\A[A-Za-z0-9_+./=-]{1,2048}\z~D', $after) || str_contains($after, $this->token($a))) {
                throw new RuntimeException('invalid_page');
            }
            $params['after'] = $after;
        }
        $result = $this->get($a, $path, $params);
        $data = $result['data'] ?? null;
        $paging = $result['paging'] ?? [];
        if (! is_array($data) || count($data) > $params['limit'] || ! array_is_list($data) || ! is_array($paging)) {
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
            || ! preg_match('~\A[A-Za-z0-9_+./=-]{1,2048}\z~D', $cursor) || str_contains($cursor, $this->token($a))) {
            throw new RuntimeException('invalid_page');
        }

        if ($cursor === $after) {
            throw new RuntimeException('invalid_page', $this->remaining !== null && str_ends_with($path, '/messages') ? self::REPEATED_CURSOR : 0);
        }

        return [$data, $cursor];
    }

    private function token(InstagramAccount $a): string
    {
        return InstagramCredentials::token($a, 'inbox');
    }

    // A write must never enter the read client's retry loop.
    public function send(InstagramAccount $a, string $recipient, #[\SensitiveParameter] array $message): array
    {
        $response = Http::acceptJson()->withToken($this->token($a))->withoutRedirecting()
            ->withOptions(config('services.instagram.inbox_ipv4') ? ['force_ip_resolve' => 'v4'] : [])
            ->connectTimeout(max(1, min(10, config('services.instagram.connect_timeout'))))
            ->timeout(max(1, min(40, config('services.instagram.inbox_timeout'))))
            ->post('https://graph.facebook.com/'.config('services.instagram.version').'/'.$a->instagram_user_id.'/messages',
                ['recipient' => ['id' => $recipient], 'message' => $message]);
        $code = $response->json('error.code');
        $id = $response->json('message_id');
        if ($response->clientError() && is_int($code) && ! $id && $response->status() !== 408) {
            return ['failed', match ($code) {
                190,102 => 'token_rejected',
                4,17,32,613,80002 => 'rate_limited',
                10,200,230 => 'permission_denied',
                default => 'rejected'
            }, null];
        }
        if (! $id) {
            return ['unknown', null, null];
        }

        return [$response->successful() && $response->json('recipient_id') === $recipient && ! $response->json('error') ? 'sent' : 'unknown', null, self::identifier($id)];
    }

    private function get(InstagramAccount $a, string $path, array $params, ?int $timeout = null): array
    {
        $token = $this->token($a);
        if (! $token || ! InstagramCredentials::facebookGraph($a) || config('services.instagram.version') !== 'v24.0'
            || ! preg_match('/^[1-9]\d{0,31}$/D', InstagramCredentials::dedicated($a) ? $a->instagram_user_id : ($a->facebook_page_id ?? ''))) {
            throw new RuntimeException('disconnected');
        }
        if ($this->remaining !== null) {
            if ($this->remaining-- <= 0) {
                throw new VerificationFailed('budget', 'Request budget reached.');
            }
            usleep(100000);
            $timeout = 5;
        }
        for ($attempt = 0; $attempt < ($this->remaining === null ? 2 : 1); $attempt++) {
            if ($attempt) {
                usleep(250000);
                $fresh = $a->fresh();
                if (! $fresh?->inboxReady() || (! $a->isDirty('inbox_access_token') && $fresh->inboxGeneration() !== $a->inboxGeneration())) {
                    throw new RuntimeException('account_changed');
                }
            }
            try {
                $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                    ->withOptions(config('services.instagram.inbox_ipv4') ? ['force_ip_resolve' => 'v4'] : [])
                    ->connectTimeout($timeout ? min(5, max(1, config('services.instagram.connect_timeout'))) : max(1, config('services.instagram.connect_timeout')))
                    ->timeout($timeout ?? max(1, config('services.instagram.inbox_timeout')))
                    ->get('https://graph.facebook.com/'.config('services.instagram.version').'/'.$path, $params);
            } catch (ConnectionException) {
                continue;
            } catch (Throwable) {
                throw new RuntimeException('unavailable');
            }
            $code = $response->json('error.code');
            $retry = $response->header('Retry-After');
            $seconds = ctype_digit($retry) ? (int) $retry : ((strtotime($retry) ?: 0) - time());
            if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 80002], true)) {
                throw new VerificationFailed('rate_limited', 'Messaging rate limit reached.', retryAfter: max(60, $seconds));
            }
            if ($response->serverError() && $retry) {
                throw new VerificationFailed('unavailable', 'Messaging temporarily unavailable.', retryAfter: max(10, $seconds));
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
