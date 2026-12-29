<?php

namespace App\Services;

use App\Models\CrmLead;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CrmFollowUps
{
    public static function transaction(Closure $operation): mixed
    {
        try {
            return DB::transaction(function () use ($operation): mixed {
                // SQLite ignores FOR UPDATE. Acquire the writer lock before reading.
                if (DB::getDriverName() === 'sqlite') {
                    DB::update('update crm_leads set id = id where 0 = 1');
                }

                return $operation();
            }, 5);
        } catch (UniqueConstraintViolationException $error) {
            throw $error;
        } catch (QueryException) {
            Log::error('CRM write failed.');
            abort(503, 'CRM write unavailable.');
        }
    }

    /** Persist the lead and its scheduling changes inside the caller's locked transaction. */
    public static function save(CrmLead $lead, ?string $action = null, ?string $note = null, ?string $clientId = null, ?string $fingerprint = null): void
    {
        $previous = $lead->getRawOriginal('next_follow_up_at');
        $changed = $lead->isDirty('next_follow_up_at') && ($previous !== null || $lead->next_follow_up_at !== null);
        $lifecycle = $lead->isDirty(['assigned_to', 'archived_at', 'closed_at']);
        if (! $action && ! $changed && (! $lifecycle || $previous === null)) {
            $lead->save();

            return;
        }

        // A lifecycle change alone must not awaken a suppressed legacy schedule.
        if (! $action && ! $changed && $lead->follow_up_revision === 0) {
            $lead->save();

            return;
        }

        $lead->follow_up_revision = (int) $lead->follow_up_revision + 1;
        $lead->save();
        DB::table('crm_reminders')->where('crm_lead_id', $lead->id)->whereNull('invalidated_at')->update(['invalidated_at' => now()]);

        if (! $action && ! $changed) {
            return;
        }
        $action ??= match (true) {
            $lead->next_follow_up_at === null => 'cleared',
            $previous === null => 'scheduled',
            default => 'rescheduled',
        };
        DB::table('crm_follow_up_history')->insert([
            'crm_lead_id' => $lead->id,
            'administrator_id' => $lead->updated_by,
            'revision' => $lead->follow_up_revision,
            'action' => $action,
            'previous_schedule' => $previous,
            'new_schedule' => $lead->next_follow_up_at,
            'note' => $note === null ? null : Crypt::encryptString($note),
            'client_id' => $clientId,
            'fingerprint' => $fingerprint === null ? null : Crypt::encryptString($fingerprint),
            'created_at' => now(),
        ]);
    }
}
