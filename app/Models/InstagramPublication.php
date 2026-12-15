<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InstagramPublication extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return array_fill_keys(['scheduled_at', 'published_at', 'next_step_at', 'started_at', 'publish_requested_at'], 'immutable_datetime');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(PublicationAsset::class)->whereNull('purged_at')->orderBy('position');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PublicationEvent::class)->latest('id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(InstagramAccount::class, 'instagram_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    #[Scope]
    protected function connected(Builder $query, InstagramAccount $a): void
    {
        $query->where('instagram_account_id', $a->id)->where('provider', $a->provider)->where('instagram_user_id', $a->instagram_user_id)->where('publishing_epoch', $a->publishing_epoch);
    }

    public function record(string $action, ?int $actor = null, ?string $container = null): void
    {
        $this->revision = ($this->revision ?? 0) + 1;
        $this->saveOrFail();
        $event = new PublicationEvent;
        $event->forceFill(['actor_id' => $actor, 'attempt' => $this->attempt ?? 0, 'action' => $action, 'status' => $this->status, 'error' => $this->error, 'container_id' => $container ?? $this->container_id]);
        $this->events()->save($event);
    }
}
