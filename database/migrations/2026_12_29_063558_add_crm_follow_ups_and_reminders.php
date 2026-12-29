<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->unsignedBigInteger('follow_up_revision')->default(0);
            $table->index(['archived_at', 'closed_at', 'next_follow_up_at', 'id'], 'crm_follow_up_due');
        });
        // Leave historical overdue leads visible without automatically notifying their owners.
        DB::table('crm_leads')->where('next_follow_up_at', '>', now())->update(['follow_up_revision' => 1]);

        Schema::create('crm_follow_up_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('crm_lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('administrator_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('revision');
            $table->string('action', 24);
            $table->dateTime('previous_schedule')->nullable();
            $table->dateTime('new_schedule')->nullable();
            $table->text('note')->nullable();
            $table->uuid('client_id')->nullable();
            $table->text('fingerprint')->nullable();
            $table->dateTime('created_at');
            $table->unique(['crm_lead_id', 'revision']);
            $table->unique(['crm_lead_id', 'client_id']);
            $table->index(['action', 'id']);
        });

        Schema::create('crm_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('crm_lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('revision');
            $table->dateTime('due_at');
            $table->dateTime('created_at');
            $table->dateTime('read_at')->nullable();
            $table->dateTime('invalidated_at')->nullable();
            $table->unique(['crm_lead_id', 'revision', 'recipient_id']);
            $table->index(['recipient_id', 'invalidated_at', 'read_at', 'id']);
            $table->index(['recipient_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_reminders');
        Schema::dropIfExists('crm_follow_up_history');
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropIndex('crm_follow_up_due');
            $table->dropColumn('follow_up_revision');
        });
    }
};
