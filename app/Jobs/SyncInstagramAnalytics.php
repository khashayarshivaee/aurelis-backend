<?php

namespace App\Jobs;

use App\Services\Instagram\AnalyticsSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncInstagramAnalytics implements ShouldQueue
{
    use Queueable;

    public int $timeout = 75;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $accountId, public string $key, public string $owner, public int $step = 0, public bool $automatic = false) {}

    public function statusKey(): string
    {
        return $this->automatic ? $this->key.':automatic' : $this->key;
    }

    public function handle(AnalyticsSync $sync): void
    {
        $sync->run($this);
    }

    public function failed(?Throwable $exception): void
    {
        app(AnalyticsSync::class)->finish($this, 'failed');
    }
}
