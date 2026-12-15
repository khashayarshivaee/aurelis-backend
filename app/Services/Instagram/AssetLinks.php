<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use App\Models\InstagramMedia;
use App\Models\InstagramMediaChild;

final class AssetLinks
{
    private static function path(InstagramAccount|InstagramMedia $record): string
    {
        return "/api/v1/instagram/assets/{$record->provider}/{$record->instagram_user_id}";
    }

    private static function link(string $path, ?string $url): ?string
    {
        // Refresh the element's src when a new signed URL replaces an expired one.
        return $url ? $path.'/'.self::version($url) : null;
    }

    public static function version(string $url): string
    {
        return substr(hash('sha256', $url), 0, 16);
    }

    public static function profile(?InstagramAccount $account): ?string
    {
        return $account ? self::link(self::path($account).'/profile', $account->profile_picture_url) : null;
    }

    public static function media(InstagramMedia $post, ?InstagramMediaChild $child = null): array
    {
        if ($post->unavailable_at !== null) {
            return ['media_url' => null, 'thumbnail_url' => null];
        }

        $path = self::path($post).'/'.$post->media_id;
        if ($child) {
            $path .= '/children/'.$child->media_id;
        }
        $asset = $child ?? $post;

        return [
            'media_url' => self::link($path.'/original', $asset->media_url),
            'thumbnail_url' => self::link($path.'/thumbnail', $asset->thumbnail_url),
        ];
    }
}
