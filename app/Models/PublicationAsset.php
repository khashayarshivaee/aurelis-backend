<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['path', 'container_id'])]
class PublicationAsset extends Model
{
    public function publication(): BelongsTo
    {
        return $this->belongsTo(InstagramPublication::class, 'instagram_publication_id');
    }
}
