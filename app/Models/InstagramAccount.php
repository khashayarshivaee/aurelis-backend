<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['slot'])]
#[Hidden(['access_token', 'publishing_token', 'inbox_access_token'])]
class InstagramAccount extends Model
{
    public const SLOT = 'primary';

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'publishing_token' => 'encrypted',
            'inbox_access_token' => 'encrypted',
            'inbox_access_failed' => 'boolean',
            'inbox_connection_epoch' => 'integer',
            'inbox_token_validated_at' => 'immutable_datetime',
            'inbox_token_expires_at' => 'immutable_datetime',
            'inbox_full_synced_at' => 'immutable_datetime',
            'inbox_synced_at' => 'immutable_datetime',
            'token_expires_at' => 'immutable_datetime',
            'analytics_synced_at' => 'immutable_datetime',
            'media_synced_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function inboxReady(): bool
    {
        return $this->provider === 'facebook' && $this->connectionStatus() === 'connected'
            && $this->facebook_page_id && $this->getRawOriginal('access_token');
    }

    public function inboxGeneration(): string
    {
        return hash('sha256', implode(':', [$this->inboxScope(), $this->publishing_epoch, $this->getRawOriginal('access_token'), $this->inbox_connection_epoch, $this->inbox_provider]));
    }

    public function setInboxCredential(#[\SensitiveParameter] ?string $token): void
    {
        $this->inbox_access_token = $token;
        $this->inbox_access_failed = false;
        $this->inbox_provider = $token === null ? 'facebook_page' : 'unified';
        $this->inbox_connection_epoch = ($this->inbox_connection_epoch ?? 0) + 1;
        $this->inbox_token_validated_at = $token === null ? null : now();
        $this->inbox_token_expires_at = null;
        $this->inbox_full_synced_at = null;
    }

    public function inboxScope(): string
    {
        return hash('sha256', implode(':', [$this->id, $this->provider, $this->instagram_user_id, $this->facebook_page_id]));
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(InstagramConversation::class, 'scope', 'inbox_scope');
    }

    public function getInboxScopeAttribute(): string
    {
        return $this->inboxScope();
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
