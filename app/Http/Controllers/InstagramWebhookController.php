<?php

namespace App\Http\Controllers;

use App\Services\Instagram\InstagramWebhooks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JsonException;
use Throwable;

final class InstagramWebhookController extends Controller
{
    private function plain(int $status, string $body = ''): Response
    {
        return response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function verify(Request $request): Response
    {
        // Preserve challenge bytes and do not accept a token modified by TrimStrings.
        parse_str((string) $request->server('QUERY_STRING'), $params);
        $token = $params['hub_verify_token'] ?? null;
        $challenge = $params['hub_challenge'] ?? null;
        if (! InstagramWebhooks::configured() || ($params['hub_mode'] ?? null) !== 'subscribe'
            || ! is_string($token) || ! hash_equals(config('services.instagram.webhook.verify_token'), $token)
            || ! is_string($challenge) || $challenge === '' || strlen($challenge) > 1024) {
            return $this->plain(403);
        }

        return $this->plain(200, $challenge);
    }

    public function receive(Request $request, InstagramWebhooks $events): Response
    {
        $signature = $request->header('X-Hub-Signature-256', '');
        if (! InstagramWebhooks::configured() || ! preg_match('/^sha256=[a-f0-9]{64}$/D', $signature)) {
            return $this->plain(403);
        }
        if ((int) $request->header('Content-Length') > 1048576) {
            return $this->plain(413);
        }
        $body = stream_get_contents($request->getContent(true), 1048577);
        if ($body === false || strlen($body) > 1048576) {
            return $this->plain(413);
        }
        if (! hash_equals('sha256='.hash_hmac('sha256', $body, config('services.instagram.webhook.secret')), $signature)) {
            return $this->plain(403);
        }
        try {
            $envelope = json_decode($body, true, 40, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return $this->plain(400);
        }
        if (! is_array($envelope) || ($envelope['object'] ?? null) !== 'instagram' || ! is_array($envelope['entry'] ?? null) || ! array_is_list($envelope['entry']) || ! $envelope['entry']) {
            return $this->plain(400);
        }
        try {
            if (! $events->accept($envelope['entry'])) {
                return $this->plain(400);
            }
        } catch (Throwable) {
            return $this->plain(503);
        }

        return $this->plain(200, 'EVENT_RECEIVED');
    }
}
