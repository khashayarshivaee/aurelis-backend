<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_message_attachments', function (Blueprint $table) {
            $table->text('private_source')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('instagram_message_attachments', function (Blueprint $table) {
            $table->dropColumn('private_source');
        });
    }
};
