<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InstagramConversation extends Model
{
    protected function casts(): array
    {
        return ['provider_activity_at' => 'immutable_datetime', 'activity_at' => 'immutable_datetime', 'synced_at' => 'immutable_datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(InstagramContact::class, 'instagram_contact_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(InstagramMessage::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(InstagramMessage::class)->ofMany(['sent_at' => 'max', 'id' => 'max']);
    }
}
