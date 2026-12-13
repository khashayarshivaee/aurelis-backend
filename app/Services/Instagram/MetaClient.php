<?php

namespace App\Services\Instagram;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class MetaClient
{
    public function verify(string $userId, #[SensitiveParameter] string $token): string
    {
        $version = config('services.instagram.version');
        if (! is_string($version) || ! preg_match('/^v[0-9]+\.[0-9]+$/D', $version)) {
            throw new HttpException(503, 'Instagram verification is not configured.');
        }

        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(max(1, config('services.instagram.connect_timeout')))
                ->timeout(max(1, config('services.instagram.timeout')))
                ->get("https://graph.instagram.com/{$version}/me", ['fields' => 'user_id,username']);
        } catch (Throwable) {
            // Do not propagate an HTTP exception with credentials or provider diagnostics.
            throw new HttpException(503, 'Instagram verification is temporarily unavailable.');
        }

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw ValidationException::withMessages(['account' => 'Instagram could not verify these credentials.']);
        }
        if (! $response->successful()) {
            throw new HttpException(503, 'Instagram verification is temporarily unavailable.');
        }

        $id = $response->json('user_id');
        $username = $response->json('username');
        if ((! is_string($id) && ! is_int($id)) || ! is_string($username) || ! preg_match('/^[A-Za-z0-9._]{1,30}$/D', $username) || str_contains($username, $token)) {
            throw new HttpException(502, 'Invalid Instagram profile response.');
        }
        if ((string) $id !== $userId) {
            throw ValidationException::withMessages(['instagram_user_id' => 'This ID does not match the Instagram account.']);
        }

        return $username;
    }
}
