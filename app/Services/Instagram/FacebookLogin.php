<?php

namespace App\Services\Instagram;

use Generator;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class FacebookLogin
{
    public function __construct(private MetaClient $client) {}

    public function discover(#[SensitiveParameter] string $token): array
    {
        return iterator_to_array($this->accounts($token), false);
    }

    public function select(#[SensitiveParameter] string $token, string $pageId, string $instagramId): array
    {
        foreach ($this->accounts($token, $pageId) as $page) {
            if ($page['facebook_page_id'] === $pageId && $page['instagram_user_id'] === $instagramId) {
                return $page;
            }
        }
        throw new VerificationFailed('page_mismatch', 'Select a linked professional account.');
    }

    public function verifyPage(#[SensitiveParameter] string $token, string $pageId, string $instagramId): string
    {
        $page = $this->client->facebook('me', $token, ['fields' => 'id,name,instagram_business_account']);
        if (! isset($page['id'])) {
            throw new HttpException(502, 'Invalid Page response.');
        }
        if ($page['id'] !== $pageId || ($page['instagram_business_account']['id'] ?? null) !== $instagramId) {
            throw new VerificationFailed('page_mismatch', 'The linked account changed.');
        }

        return $this->name($page, $token);
    }

    private function accounts(#[SensitiveParameter] string $token, ?string $selectedPage = null): Generator
    {
        $grants = [];
        foreach ($this->rows('me/permissions', $token, 'permission,status') as $row) {
            if (($row['status'] ?? null) === 'granted') {
                $grants[] = $row['permission'] ?? null;
            }
        }
        if (array_diff(['pages_show_list', 'pages_read_engagement', 'instagram_basic'], $grants)) {
            throw new VerificationFailed('missing_permissions', 'Grant Page listing, engagement and Instagram profile access.');
        }

        $fields = 'id,name,instagram_business_account{id,username}'.($selectedPage !== null ? ',access_token' : '');
        foreach ($this->rows('me/accounts', $token, $fields) as $row) {
            $ig = $row['instagram_business_account'] ?? null;
            if ($ig === null || ($selectedPage !== null && ($row['id'] ?? null) !== $selectedPage)) {
                continue;
            }
            $id = $row['id'] ?? null;
            $igId = $ig['id'] ?? null;
            $username = $ig['username'] ?? null;
            if (! is_string($id) || ! preg_match('/^[1-9][0-9]{0,31}$/D', $id)
                || ! is_string($igId) || ! preg_match('/^[1-9][0-9]{0,31}$/D', $igId)
                || ! is_string($username) || ! preg_match('/^[a-z0-9._]{1,30}$/iD', $username)
                || str_contains($username, $token)) {
                throw new HttpException(502, 'Invalid linked account.');
            }
            $item = ['facebook_page_id' => $id, 'facebook_page_name' => $this->name($row, $token), 'instagram_user_id' => $igId, 'username' => $username];
            if ($selectedPage !== null) {
                $credential = $row['access_token'] ?? null;
                if (! is_string($credential) || ! preg_match('/^[A-Za-z0-9._~+\/=-]{1,4096}$/D', $credential)) {
                    throw new VerificationFailed('permission_denied', 'Page access unavailable.');
                }
                $item['access_token'] = $credential;
                $item['publishing_granted'] = in_array('instagram_content_publish', $grants, true);
            }
            yield $item;
        }
    }

    private function name(#[SensitiveParameter] array $page, #[SensitiveParameter] string $token): string
    {
        $name = $page['name'] ?? null;
        if (! is_string($name) || str_contains($name, $token) || (isset($page['access_token']) && str_contains($name, $page['access_token']))) {
            throw new HttpException(502, 'Invalid Page name.');
        }

        return $name;
    }

    private function rows(string $path, #[SensitiveParameter] string $token, string $fields): Generator
    {
        $query = ['fields' => $fields, 'limit' => 100];
        for ($i = 0; $i < 10; $i++) {
            $result = $this->client->facebook($path, $token, $query);
            if (! is_array($result['data'] ?? null)) {
                throw new HttpException(502, 'Invalid Page response.');
            }
            yield from $result['data'];
            if (empty($result['paging']['next'])) {
                return;
            }
            // Never follow a provider-supplied URL that could contain credentials.
            $cursor = $result['paging']['cursors']['after'] ?? null;
            if (! is_string($cursor) || $cursor === '' || str_contains($cursor, $token)) {
                break;
            }
            $query['after'] = $cursor;
        }

        throw new HttpException(502, 'Could not complete account discovery.');
    }
}
