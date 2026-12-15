<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource->only(['id', 'revision', 'type', 'caption', 'status', 'error', 'scheduled_at', 'published_at', 'created_at', 'created_by', 'attempt', 'media_id']) + [
            'assets' => $this->assets->map(fn ($a) => $a->only(['id', 'kind', 'position'])),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn ($e) => $e->only(['actor_id', 'action', 'attempt', 'created_at', 'status', 'error']))),
        ];
    }
}
