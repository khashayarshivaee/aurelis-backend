<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_accounts', function (Blueprint $table) {
            $table->timestamp('media_synced_at')->nullable();
        });
        Schema::create('instagram_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instagram_account_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('instagram_user_id', 32);
            $table->string('media_id', 32);
            $table->text('caption')->nullable();
            $table->string('media_type', 24)->nullable();
            $table->string('media_product_type', 32)->nullable();
            $table->string('kind', 16)->nullable();
            $table->text('media_url')->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->text('permalink')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('like_count')->nullable();
            $table->unsignedBigInteger('comments_count')->nullable();
            $table->timestamp('synced_at');
            $scope = ['instagram_account_id', 'provider', 'instagram_user_id'];
            $table->unique([...$scope, 'media_id'], 'ig_media_identity');
            $table->index([...$scope, 'published_at', 'id'], 'ig_media_chronology');
            $table->index([...$scope, 'kind', 'published_at'], 'ig_media_type');
        });
        Schema::create('instagram_media_children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instagram_media_id')->constrained('instagram_media')->cascadeOnDelete();
            $table->string('media_id', 32);
            $table->unsignedInteger('position');
            $table->string('media_type', 24)->nullable();
            $table->text('media_url')->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->timestamp('synced_at');
            $table->unique(['instagram_media_id', 'media_id'], 'ig_child_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_media_children');
        Schema::dropIfExists('instagram_media');
        Schema::table('instagram_accounts', fn (Blueprint $table) => $table->dropColumn('media_synced_at'));
    }
};
