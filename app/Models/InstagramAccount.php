<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['slot'])]
#[Hidden(['access_token'])]
class InstagramAccount extends Model
{
    public const SLOT = 'primary';

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function connectionStatus(): string
    {
        return $this->token_expires_at?->isPast() ? 'expired' : $this->status;
    }
}
