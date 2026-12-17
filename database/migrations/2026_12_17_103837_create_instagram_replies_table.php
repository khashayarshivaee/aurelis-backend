<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_conversations', function (Blueprint $t) {
            $t->dateTime('provider_activity_at')->nullable();
        });
        Schema::create('instagram_replies', function (Blueprint $t) {
            $t->uuid('client_id')->primary();
            $t->foreignId('instagram_conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->char('generation', 64);
            $t->char('payload_hash', 64);
            $t->unsignedInteger('attempt');
            $t->string('status', 12);
            $t->string('reason', 40)->nullable();
            $t->char('provider_hash', 64)->nullable();
            $t->foreignId('instagram_message_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->index(['instagram_conversation_id', 'provider_hash'], 'ig_reply_match');
            $t->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_replies');
        Schema::table('instagram_conversations', fn (Blueprint $t) => $t->dropColumn('provider_activity_at'));
    }
};
