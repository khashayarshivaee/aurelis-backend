<?php

namespace App\Http\Resources;

use App\Services\Instagram\AssetLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstagramMediaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return AssetLinks::media($this->resource) + $this->resource->only(['media_id', 'media_type', 'kind', 'media_product_type', 'caption', 'permalink', 'published_at', 'like_count', 'comments_count', 'synced_at']) + [
            'children' => $this->whenLoaded('children', fn () => $this->children->map(fn ($child) => $child->only(['media_id', 'media_type']) + AssetLinks::media($this->resource, $child))),
        ];
    }
}
