<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class InstagramMessageReceived implements ShouldDispatchAfterCommit
{
    public function __construct(public int $accountId, public int $conversationId, public int $messageId, public string $direction) {}
}
