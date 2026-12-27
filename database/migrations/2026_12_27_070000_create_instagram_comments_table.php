<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instagram_media_id')->constrained('instagram_media')->cascadeOnDelete();
            $table->string('comment_id', 32);
            $table->string('parent_comment_id', 32)->nullable();
            $table->unsignedBigInteger('root_id')->nullable()->index();
            $table->boolean('business')->default(false);
            $table->dateTime('read_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->index(['root_id', 'deleted_at', 'business', 'id'], 'ig_reply_state');
            $table->index(['instagram_media_id', 'root_id', 'deleted_at', 'published_at'], 'ig_comment_list');
            $table->text('username')->nullable();
            $table->longText('body')->nullable();
            $table->unsignedBigInteger('like_count')->nullable();
            $table->boolean('hidden')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('synced_at');
            $table->unique(['instagram_media_id', 'comment_id'], 'ig_comment_identity');
            $table->index(['instagram_media_id', 'parent_comment_id', 'published_at'], 'ig_comment_thread');
        });
        Schema::create('instagram_comment_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comment_id')->constrained('instagram_comments')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('client_id')->unique();
            $table->char('generation', 64);
            $table->char('fingerprint', 64);
            $table->string('action', 12);
            $table->string('status', 12);
            $table->string('reason', 32)->nullable();
            $table->timestamps();
            $table->index(['comment_id', 'status'], 'ig_action_state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_comment_actions');
        Schema::dropIfExists('instagram_comments');
    }
};
