<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstagramContact extends Model
{
    protected $hidden = ['avatar', 'participant_id'];

    protected function casts(): array
    {
        return ['avatar' => 'encrypted', 'synced_at' => 'immutable_datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(InstagramAccount::class, 'instagram_account_id');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(InstagramConversation::class);
    }
}
