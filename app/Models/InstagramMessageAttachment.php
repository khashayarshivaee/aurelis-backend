<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstagramMessageAttachment extends Model
{
    protected $hidden = ['private_source'];

    protected function casts(): array
    {
        return ['private_source' => 'encrypted'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(InstagramMessage::class, 'instagram_message_id');
    }
}
