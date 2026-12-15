<?php

namespace App\Jobs;

use App\Models\InstagramPublication;
use App\Publishing\Publisher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PublishInstagram implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 100;

    public int $uniqueFor = 180;

    public function __construct(public int $publicationId)
    {
        $this->onQueue('instagram-publishing');
    }

    public function uniqueId(): string
    {
        return (string) $this->publicationId;
    }

    public function handle(Publisher $publisher): void
    {
        Cache::lock('publish:'.$this->publicationId, 130)->get(fn () => $publisher->step($this->publicationId));
    }

    public static function recover(): void
    {
        if (config('queue.default') === 'sync') {
            return;
        }
        InstagramPublication::whereIn('status', ['scheduled', 'queued', 'processing'])->where('next_step_at', '<=', now())->eachById(fn ($p) => self::dispatch($p->id));
    }
}
