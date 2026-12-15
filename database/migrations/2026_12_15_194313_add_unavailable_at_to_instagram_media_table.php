<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('instagram_media', function (Blueprint $table): void {
            $table->timestamp('unavailable_at')->nullable();
            $table->index(['instagram_account_id', 'provider', 'instagram_user_id', 'unavailable_at'], 'ig_media_availability');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('instagram_media', function (Blueprint $table): void {
            $table->dropIndex('ig_media_availability');
            $table->dropColumn('unavailable_at');
        });
    }
};
