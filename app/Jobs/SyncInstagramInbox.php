<?php

namespace App\Jobs;

use App\Services\Instagram\InboxSync;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncInstagramInbox implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [15, 60];

    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public function __construct(public int $accountId, public string $key, public string $owner) {}

    public function handle(InboxSync $sync): void
    {
        $sync->run($this);
    }

    public function failed(?Throwable $exception): void
    {
        app(InboxSync::class)->finish($this, 'failed');
    }
}
