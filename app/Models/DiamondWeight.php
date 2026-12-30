<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class DiamondWeight extends Model
{
    use HasFactory;

    protected $fillable = ['carat_hundredths', 'sort_order', 'is_active'];

    protected $hidden = ['pivot'];

    protected $casts = ['sort_order' => 'integer', 'is_active' => 'boolean', 'carat_hundredths' => 'integer'];

    protected $appends = ['carat'];

    public function getCaratAttribute(): string
    {
        return sprintf('%d.%02d', intdiv($this->carat_hundredths, 100), $this->carat_hundredths % 100);
    }

    public function shapes(): BelongsToMany
    {
        return $this->belongsToMany(DiamondShape::class, 'diamond_shape_weights')->withPivot('is_active')->withTimestamps();
    }
}
