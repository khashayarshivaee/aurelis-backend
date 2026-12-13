<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramAudienceSnapshot extends Model
{
    protected $fillable = ['dimension', 'day', 'instagram_account_id', 'instagram_user_id', 'provider'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['synced_at' => 'immutable_datetime', 'buckets' => 'array'];
    }
}
