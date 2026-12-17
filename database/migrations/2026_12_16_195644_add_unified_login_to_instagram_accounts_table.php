<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_accounts', function (Blueprint $t) {
            $t->boolean('unified_login')->default(false);
            $t->unsignedBigInteger('connection_epoch')->default(0);
            $t->json('connection_snapshot')->nullable();
            $t->dateTime('connection_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        // Old workers must not silently resume publishing using dormant credentials.
        DB::table('instagram_accounts')->where('unified_login', true)->update(['status' => 'disconnected']);
        Schema::table('instagram_accounts', fn (Blueprint $t) => $t->dropColumn(['unified_login', 'connection_epoch', 'connection_snapshot', 'connection_verified_at']));
    }
};
