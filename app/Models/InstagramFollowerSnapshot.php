<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramFollowerSnapshot extends Model
{
    protected $fillable = ['day', 'instagram_account_id', 'instagram_user_id', 'provider'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['synced_at' => 'immutable_datetime', 'followers' => 'integer'];
    }
}
