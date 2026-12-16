<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstagramMessage extends Model
{
    protected $hidden = ['body', 'context'];

    protected function casts(): array
    {
        return ['context' => 'encrypted:array', 'body' => 'encrypted', 'sent_at' => 'immutable_datetime', 'synced_at' => 'immutable_datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InstagramConversation::class, 'instagram_conversation_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(InstagramMessageAttachment::class);
    }
}
