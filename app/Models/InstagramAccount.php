<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['slot'])]
#[Hidden(['access_token', 'publishing_token'])]
class InstagramAccount extends Model
{
    public const SLOT = 'primary';

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'publishing_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'analytics_synced_at' => 'immutable_datetime',
            'media_synced_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function media(): HasMany
    {
        return $this->hasMany(InstagramMedia::class)->where('instagram_user_id', $this->instagram_user_id)->where('provider', $this->provider);
    }

    public function activeMedia(): HasMany
    {
        return $this->media()->whereNull('instagram_media.unavailable_at');
    }

    public function connectionStatus(): string
    {
        return $this->token_expires_at?->isPast() ? 'expired' : $this->status;
    }
}
