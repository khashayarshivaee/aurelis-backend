<?php

namespace App\Jobs;

use App\Services\Instagram\InstagramWebhooks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessInstagramWebhook implements ShouldQueue
{
    use Queueable;

    public int $timeout = 40;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $eventId) {}

    public function handle(InstagramWebhooks $events): void
    {
        $events->process($this->eventId);
    }
}
