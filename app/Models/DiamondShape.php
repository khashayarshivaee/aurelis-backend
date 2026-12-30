<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class DiamondShape extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'slug', 'icon_key', 'sort_order', 'is_active'];

    protected $hidden = ['pivot'];

    protected $casts = ['sort_order' => 'integer', 'is_active' => 'boolean'];

    public function weights(): BelongsToMany
    {
        return $this->belongsToMany(DiamondWeight::class, 'diamond_shape_weights')->withPivot('is_active')->withTimestamps();
    }
}
