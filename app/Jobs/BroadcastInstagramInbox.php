<?php

namespace App\Jobs;

use App\Models\InstagramAccount;
use App\Services\Instagram\CommentRealtime;
use App\Services\Instagram\InboxRealtime;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Broadcast;
use RuntimeException;
use Throwable;

final class BroadcastInstagramInbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 10;

    public array $backoff = [3, 15];

    public function __construct(public string $channel, public array $data) {}

    public function handle(): void
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->find($this->data['account_id']);
        $comments = str_starts_with($this->channel, 'instagram.comments.');
        $settings = $a ? ($comments ? CommentRealtime::settings($a) : InboxRealtime::settings($a)) : null;
        if (($settings['channel'] ?? null) !== $this->channel) {
            return;
        }
        try {
            Broadcast::connection('reverb')->broadcast([new PrivateChannel($this->channel)], $comments ? 'comments.changed' : 'inbox.changed', $this->data);
        } catch (Throwable) {
            throw new RuntimeException('Inbox broadcast transport unavailable.');
        }
    }
}
