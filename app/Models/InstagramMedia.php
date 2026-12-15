<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstagramMedia extends Model
{
    protected $table = 'instagram_media';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['unavailable_at' => 'immutable_datetime', 'published_at' => 'immutable_datetime', 'synced_at' => 'immutable_datetime'];
    }

    public function children(): HasMany
    {
        return $this->hasMany(InstagramMediaChild::class)->orderBy('position');
    }
}
