<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class WebhookSubscriptions
{
    public const FIELDS = ['messages', 'message_reactions', 'messaging_seen', 'messaging_postbacks'];

    private function client(InstagramAccount $a): PendingRequest
    {
        $version = config('services.instagram.version');
        $current = $a->fresh();
        if (! InstagramWebhooks::connected($current) || $version !== 'v24.0' || $current->inboxGeneration() !== $a->inboxGeneration()) {
            throw new RuntimeException('Check Unified Login.');
        }

        return Http::baseUrl("https://graph.facebook.com/$version/$a->instagram_user_id")
            ->acceptJson()->withToken(InstagramCredentials::token($a, 'inbox'))->withoutRedirecting()
            ->connectTimeout(3)->timeout(12);
    }

    public function fields(InstagramAccount $a, string $appId): array
    {
        if (! preg_match('/^[1-9]\d{0,31}$/D', $appId)) {
            throw new RuntimeException('Specify the app ID.');
        }
        $response = $this->client($a)->get('subscribed_apps', ['fields' => 'id,subscribed_fields']);
        $data = $response->json('data');
        if (! $response->ok() || ! is_array($data) || ! array_is_list($data) || $response->json('error') || $response->json('paging.next') || $response->json('paging.has_next_page') || $response->json('partial')) {
            throw new RuntimeException('Incomplete subscription list.');
        }
        foreach ($data as $row) {
            if (! is_string($row['id'] ?? null)) {
                throw new RuntimeException('Invalid subscription.');
            }
            if ($row['id'] !== $appId) {
                continue;
            }
            $fields = $row['subscribed_fields'] ?? null;
            if (! is_array($fields) || ! array_is_list($fields)) {
                throw new RuntimeException('Cannot preserve subscriptions.');
            }
            foreach ($fields as $field) {
                if (! is_string($field) || ! preg_match('/^[a-z_]{1,64}$/D', $field)) {
                    throw new RuntimeException('Invalid field.');
                }
            }

            return $fields;
        }

        if ($data) {
            throw new RuntimeException('Cannot confirm application identity.');
        }

        return [];
    }

    public function subscribe(InstagramAccount $a, string $appId): void
    {
        $before = $this->fields($a, $appId);
        if (! array_diff(self::FIELDS, $before)) {
            return;
        }
        $fields = array_unique([...$before, ...self::FIELDS]);
        $result = $this->client($a)->asForm()->post('subscribed_apps', ['subscribed_fields' => implode(',', $fields)]);
        if (! $result->ok() || $result->json('success') !== true || $result->json('error')) {
            throw new RuntimeException('Subscription not confirmed.');
        }
    }
}
