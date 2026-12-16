<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_accounts', function (Blueprint $t) {
            $t->text('inbox_access_token')->nullable();
            $t->string('inbox_provider', 24)->default('facebook_page');
            $t->boolean('inbox_access_failed')->default(false);
            $t->dateTime('inbox_token_validated_at')->nullable();
            $t->dateTime('inbox_token_expires_at')->nullable();
            $t->unsignedBigInteger('inbox_connection_epoch')->default(0);
            $t->dateTime('inbox_full_synced_at')->nullable();
            $t->dateTime('inbox_synced_at')->nullable();
        });
        Schema::table('instagram_messages', function (Blueprint $t) {
            $t->string('content_kind', 16)->nullable();
            $t->mediumText('context')->nullable();
        });
        Schema::create('instagram_inbox_runs', function (Blueprint $t) {
            $t->foreignId('instagram_account_id')->primary()->constrained()->cascadeOnDelete();
            $t->char('generation', 64);
            $t->char('owner', 32)->nullable();
            $t->json('progress');
            $t->longText('checkpoint')->nullable();
            $t->longText('seen')->nullable();
            $t->dateTime('lease_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_inbox_runs');
        Schema::table('instagram_messages', fn (Blueprint $t) => $t->dropColumn(['content_kind', 'context']));
        Schema::table('instagram_accounts', fn (Blueprint $t) => $t->dropColumn(['inbox_access_token', 'inbox_access_failed', 'inbox_provider', 'inbox_token_validated_at', 'inbox_token_expires_at', 'inbox_connection_epoch', 'inbox_full_synced_at', 'inbox_synced_at']));
    }
};
