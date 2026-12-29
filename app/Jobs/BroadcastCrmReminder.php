<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class BroadcastCrmReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 10;

    public array $backoff = [3, 15];

    public function __construct(public int $reminderId) {}

    public function handle(): void
    {
        if (! config('services.crm_reminders.enabled')) {
            return;
        }
        $reminder = DB::table('crm_reminders')->whereNull('invalidated_at')->whereNull('read_at')->find($this->reminderId);
        if (! $reminder || ! User::find($reminder->recipient_id)?->can('administrator')) {
            return;
        }
        try {
            Broadcast::connection('reverb')->broadcast(
                [new PrivateChannel('crm.reminders.'.$reminder->recipient_id)],
                'reminder.created',
                ['reminder_id' => $reminder->id, 'lead_id' => $reminder->crm_lead_id, 'revision' => $reminder->revision]
            );
        } catch (Throwable) {
            throw new RuntimeException('CRM broadcast transport unavailable.');
        }
    }
}
