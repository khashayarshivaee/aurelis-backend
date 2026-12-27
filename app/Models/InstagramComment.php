<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class InstagramComment extends Model
{
    public $timestamps = false;

    protected $hidden = ['body', 'username', 'comment_id', 'parent_comment_id'];

    public function media(): BelongsTo
    {
        return $this->belongsTo(InstagramMedia::class, 'instagram_media_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'root_id')->whereNull('deleted_at');
    }

    public static function owned(InstagramAccount $a): Builder
    {
        return self::whereIn('instagram_media_id', $a->activeMedia()->select('id'))->whereNull('deleted_at');
    }

    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'username' => 'encrypted',
            'hidden' => 'boolean', 'business' => 'boolean',
            'published_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
        ];
    }
}
