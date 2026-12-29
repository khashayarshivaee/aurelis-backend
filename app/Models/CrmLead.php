<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class CrmLead extends Model
{
    use HasFactory;

    public const OPEN = ['new', 'contacted', 'qualified', 'quotation', 'negotiation'];

    public const STAGES = [...self::OPEN, 'won', 'lost'];

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public const SOURCES = ['manual', 'whatsapp', 'telephone', 'in_store', 'instagram_contact', 'instagram_comment'];

    protected $fillable = ['title', 'product_interest', 'instagram_media_id', 'estimated_value', 'currency', 'lead_source', 'priority', 'assigned_to', 'expected_closing_date', 'next_follow_up_at', 'internal_notes'];

    protected $hidden = ['internal_notes', 'lost_reason', 'client_id', 'creation_fingerprint'];

    protected $attributes = ['follow_up_revision' => 0, 'status' => 'new', 'currency' => 'AED', 'priority' => 'normal', 'lead_source' => 'manual'];

    protected function casts(): array
    {
        return [
            'estimated_value' => 'decimal:2',
            'next_follow_up_at' => 'immutable_datetime',
            'follow_up_revision' => 'integer',
            'closed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'internal_notes' => 'encrypted',
            'lost_reason' => 'encrypted',
            'creation_fingerprint' => 'encrypted',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(CrmCustomer::class, 'crm_customer_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->select('id', 'name as display_name');
    }

    public function recordStage(?string $previous, ?string $reason = null): void
    {
        DB::table('crm_lead_stage_history')->insert([
            'crm_lead_id' => $this->id,
            'previous_status' => $previous,
            'new_status' => $this->status,
            'administrator_id' => $this->updated_by,
            'reason' => $reason === null ? null : Crypt::encryptString($reason),
            'created_at' => now(),
        ]);
    }
}
