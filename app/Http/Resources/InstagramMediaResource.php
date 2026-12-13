<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstagramMediaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource->only(['media_id', 'media_type', 'kind', 'media_product_type', 'caption', 'media_url', 'thumbnail_url', 'permalink', 'published_at', 'like_count', 'comments_count', 'synced_at']) + [
            'children' => $this->whenLoaded('children', fn () => $this->children->map->only(['media_id', 'media_type', 'media_url', 'thumbnail_url'])),
        ];
    }
}
