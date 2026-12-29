<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('crm_customer_id')->constrained()->restrictOnDelete();
            $table->string('title', 150);
            $table->text('product_interest')->nullable();
            $table->unsignedBigInteger('instagram_media_id')->nullable();
            // SQLite's decimal affinity converts fractional values to binary floats.
            if (DB::getDriverName() === 'sqlite') {
                $table->string('estimated_value', 15)->nullable();
            } else {
                $table->decimal('estimated_value', 14, 2)->nullable();
            }
            $table->enum('currency', ['AED'])->default('AED');
            $table->string('lead_source', 32);
            $table->enum('priority', ['low', 'normal', 'high', 'urgent'])->default('normal');
            $table->foreignId('assigned_to')->constrained('users')->restrictOnDelete();
            $table->date('expected_closing_date')->nullable();
            $table->dateTime('next_follow_up_at')->nullable();
            $table->text('internal_notes')->nullable();
            $table->enum('status', ['new', 'contacted', 'qualified', 'quotation', 'negotiation', 'won', 'lost'])->default('new');
            $table->dateTime('closed_at')->nullable();
            $table->text('lost_reason')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('archived_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('archived_at')->nullable();
            $table->uuid('client_id')->unique();
            $table->text('creation_fingerprint');
            $table->timestamps();
            $table->index(['archived_at', 'status', 'id']);
            $table->index(['archived_at', 'next_follow_up_at', 'id']);
            $table->index(['archived_at', 'created_at', 'id']);
        });

        Schema::create('crm_lead_stage_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('crm_lead_id')->constrained()->restrictOnDelete();
            $table->string('previous_status', 16)->nullable();
            $table->string('new_status', 16);
            $table->foreignId('administrator_id')->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->dateTime('created_at');
            $table->index(['crm_lead_id', 'id']);
        });

        foreach (['UPDATE', 'DELETE'] as $action) {
            $trigger = "CREATE TRIGGER crm_lead_history_no_{$action} BEFORE {$action} ON crm_lead_stage_history";
            DB::statement(DB::getDriverName() === 'sqlite'
                ? "{$trigger} BEGIN SELECT RAISE(ABORT, 'Lead history is append-only'); END"
                : "{$trigger} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lead history is append-only'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_lead_stage_history');
        Schema::dropIfExists('crm_leads');
    }
};
