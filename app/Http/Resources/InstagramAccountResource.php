<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstagramAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $account = $this->resource;

        return [
            'provider' => $account?->provider,
            'facebook_page_id' => $account?->facebook_page_id,
            'facebook_page_name' => $account?->facebook_page_name,
            'biography' => $account?->biography,
            'profile_picture_url' => $account?->profile_picture_url,
            'followers_count' => $account?->followers_count,
            'follows_count' => $account?->follows_count,
            'media_count' => $account?->media_count,
            'status' => $account?->connectionStatus() ?? 'disconnected',
            'instagram_user_id' => $account?->instagram_user_id,
            'username' => $account?->username,
            'token_expires_at' => $account?->token_expires_at?->toISOString(),
            'last_synced_at' => $account?->last_synced_at?->toISOString(),
        ];
    }
}
