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
            'status' => $account?->connectionStatus() ?? 'disconnected',
            'instagram_user_id' => $account?->instagram_user_id,
            'username' => $account?->username,
            'token_expires_at' => $account?->token_expires_at?->toISOString(),
            'last_synced_at' => $account?->last_synced_at?->toISOString(),
        ];
    }
}
