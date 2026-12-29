<?php

namespace App\Services;

use App\Jobs\BroadcastCrmReminder;
use App\Models\CrmLead;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class CrmReminders
{
    public const BATCH = 100;

    public function generate(): int
    {
        if (! config('services.crm_reminders.enabled')) {
            return 0;
        }
        $ids = CrmLead::whereNull('archived_at')->whereNull('closed_at')->whereIn('status', CrmLead::OPEN)
            ->where('next_follow_up_at', '<=', now())->where('follow_up_revision', '>', 0)
            ->whereExists(fn (Builder $users) => $users->from('users')->whereColumn('users.id', 'crm_leads.assigned_to')
                ->where('role', 'administrator')->where('is_active', true))
            ->whereNotExists(fn (Builder $reminders) => $reminders->from('crm_reminders')
                ->whereColumn('crm_lead_id', 'crm_leads.id')->whereColumn('revision', 'crm_leads.follow_up_revision')
                ->whereColumn('recipient_id', 'crm_leads.assigned_to'))
            ->orderBy('next_follow_up_at')->orderBy('id')->limit(self::BATCH)->pluck('id');

        $created = 0;
        foreach ($ids as $id) {
            $created += CrmFollowUps::transaction(fn (): int => $this->create($id));
        }

        return $created;
    }

    private function create(int $id): int
    {
        $lead = CrmLead::lockForUpdate()->find($id);
        if (! $lead || $lead->archived_at || ! in_array($lead->status, CrmLead::OPEN, true)
            || ! $lead->next_follow_up_at || $lead->next_follow_up_at->isFuture() || ! $lead->follow_up_revision) {
            return 0;
        }
        $recipient = User::lockForUpdate()->find($lead->assigned_to);
        if (! $recipient?->can('administrator')) {
            return 0;
        }
        $key = ['crm_lead_id' => $id, 'revision' => $lead->follow_up_revision, 'recipient_id' => $recipient->id];
        if (DB::table('crm_reminders')->where($key)->exists()) {
            return 0;
        }
        $reminder = DB::table('crm_reminders')->insertGetId($key + ['due_at' => $lead->next_follow_up_at, 'created_at' => now()]);
        DB::afterCommit(function () use ($reminder): void {
            try {
                Queue::connection('redis')->pushOn('crm-broadcasts', new BroadcastCrmReminder($reminder));
            } catch (Throwable) {
                logger()->warning('CRM reminder broadcast could not be queued.');
            }
        });

        return 1;
    }
}
