<?php

namespace App\Jobs;

use App\Services\Instagram\MediaSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncInstagramMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public function __construct(public int $accountId, public string $key, public string $owner, public bool $incremental, public bool $automatic = false) {}

    public function handle(MediaSync $sync): void
    {
        $sync->run($this);
    }

    public function failed(?Throwable $exception): void
    {
        app(MediaSync::class)->fail($this);
    }
}
