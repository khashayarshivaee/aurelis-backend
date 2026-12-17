<?php

namespace App\Http\Resources;

use App\Services\Instagram\AssetLinks;
use App\Services\Instagram\InstagramCapabilities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstagramAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $account = $this->resource;

        return [
            'method' => $account?->unified_login ? 'unified' : $account?->provider,
            'epoch' => $account?->connection_epoch ?? 0,
            'can_promote' => (bool) ($request->user()?->can('administrator') && $account && ! $account->unified_login && $account->inbox_provider === 'unified' && $account->getRawOriginal('inbox_access_token') && ! $account->inbox_token_expires_at?->isPast()),
            'capabilities' => InstagramCapabilities::states($account),
            'verified_at' => $account?->connection_verified_at?->toISOString(),
            'provider' => $account?->provider,
            'facebook_page_id' => $account?->facebook_page_id,
            'facebook_page_name' => $account?->facebook_page_name,
            'biography' => $account?->biography,
            'profile_picture_url' => AssetLinks::profile($account),
            'followers_count' => $account?->followers_count,
            'follows_count' => $account?->follows_count,
            'media_count' => $account?->media_count,
            'status' => $account?->connectionStatus() ?? 'disconnected',
            'instagram_user_id' => $account?->instagram_user_id,
            'username' => $account?->username,
            'token_expires_at' => ($account?->unified_login ? $account->inbox_token_expires_at : $account?->token_expires_at)?->toISOString(),
            'last_synced_at' => $account?->last_synced_at?->toISOString(),
        ];
    }
}
