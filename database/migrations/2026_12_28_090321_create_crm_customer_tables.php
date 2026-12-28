<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('display_name', 150);
            $table->text('phone')->nullable();
            $table->text('email')->nullable();
            $table->char('country', 2)->nullable();
            $table->string('preferred_language', 35)->nullable();
            $table->string('creation_source', 32);
            $table->uuid('client_id')->nullable()->unique();
            $table->text('creation_fingerprint')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('updated_by')->constrained('users');
            $table->foreignId('archived_by')->nullable()->constrained('users');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['archived_at', 'display_name', 'id']);
        });

        Schema::create('crm_customer_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('crm_customer_id')->constrained()->restrictOnDelete();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('linked_by')->constrained('users');
            $table->timestamps();
            $table->unique(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_customer_sources');
        Schema::dropIfExists('crm_customers');
    }
};
