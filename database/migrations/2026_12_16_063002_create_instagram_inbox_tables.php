<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_contacts', function (Blueprint $t) {
            $t->charset = 'utf8mb4';
            $t->foreignId('instagram_account_id')->constrained()->cascadeOnDelete();
            $t->id();
            $t->string('instagram_user_id', 32);
            $t->string('facebook_page_id', 32);
            $t->string('participant_id', 32);
            $t->string('username')->nullable();
            $t->string('name')->nullable();
            $t->text('avatar')->nullable();
            $t->dateTime('synced_at');
            $t->timestamps();
            $t->unique(['instagram_account_id', 'instagram_user_id', 'facebook_page_id', 'participant_id'], 'ig_contact_scope');
        });
        Schema::create('instagram_conversations', function (Blueprint $t) {
            $t->charset = 'utf8mb4';
            $t->id();
            $t->foreignId('instagram_contact_id')->constrained()->cascadeOnDelete();
            $t->char('scope', 64);
            $t->text('external_id');
            $t->char('external_hash', 64);
            $t->unique(['scope', 'external_hash']);
            $t->dateTime('activity_at');
            $t->dateTime('synced_at');
            $t->timestamps();
            $t->index(['scope', 'activity_at', 'id']);
        });
        Schema::create('instagram_messages', function (Blueprint $t) {
            $t->charset = 'utf8mb4';
            $t->id();
            $t->foreignId('instagram_conversation_id')->constrained()->cascadeOnDelete();
            $t->text('external_id');
            $t->char('external_hash', 64);
            $t->unique(['instagram_conversation_id', 'external_hash'], 'ig_message_identity');
            $t->string('direction', 8);
            $t->mediumText('body')->nullable();
            $t->dateTime('sent_at');
            $t->dateTime('synced_at');
            $t->timestamps();
            $t->index(['instagram_conversation_id', 'sent_at', 'id'], 'ig_message_order');
            $t->index(['instagram_conversation_id', 'direction', 'id'], 'ig_incoming');
        });
        Schema::create('instagram_message_attachments', function (Blueprint $t) {
            $t->charset = 'utf8mb4';
            $t->id();
            $t->foreignId('instagram_message_id')->constrained()->cascadeOnDelete();
            $t->char('external_hash', 64);
            $t->string('kind', 16);
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->dateTime('synced_at');
            $t->timestamps();
            $t->unique(['instagram_message_id', 'external_hash'], 'ig_attachment_identity');
        });
        Schema::create('instagram_conversation_reads', function (Blueprint $t) {
            $t->foreignId('instagram_conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('through_id');
            $t->dateTime('read_at');
            $t->primary(['instagram_conversation_id', 'user_id'], 'ig_read_user');
        });
    }

    public function down(): void
    {
        foreach (['conversation_reads', 'message_attachments', 'messages', 'conversations', 'contacts'] as $name) {
            Schema::dropIfExists('instagram_'.$name);
        }
    }
};
