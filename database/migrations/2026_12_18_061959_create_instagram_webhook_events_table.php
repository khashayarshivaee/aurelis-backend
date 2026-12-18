<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_webhook_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instagram_account_id')->constrained()->cascadeOnDelete();
            $t->char('generation', 64);
            $t->char('dedup_key', 64)->unique();
            $t->string('type', 32);
            $t->dateTime('provider_at', 3)->nullable();
            $t->mediumText('payload')->nullable();
            $t->string('status', 16);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('error', 40)->nullable();
            $t->dateTime('received_at')->index();
            $t->dateTime('processed_at')->nullable();
            $t->dateTime('available_at')->nullable();
            $t->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_webhook_events');
    }
};
