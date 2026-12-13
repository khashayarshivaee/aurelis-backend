<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramMediaInsight extends Model
{
    protected $fillable = ['instagram_media_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['synced_at' => 'immutable_datetime', 'observations' => 'array'];
    }
}
