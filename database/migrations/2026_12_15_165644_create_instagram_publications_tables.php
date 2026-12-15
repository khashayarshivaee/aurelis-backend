<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_accounts', function (Blueprint $t): void {
            $t->unsignedInteger('publishing_epoch')->default(0);
            $t->text('publishing_token')->nullable();
        });
        Schema::create('instagram_publications', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('instagram_account_id')->constrained()->restrictOnDelete();
            $t->string('provider', 16);
            $t->string('instagram_user_id', 32);
            $t->unsignedInteger('publishing_epoch');
            $t->foreignId('created_by')->constrained('users');
            $t->string('type', 16);
            $t->text('caption')->nullable();
            $t->string('status', 20)->default('draft');
            $t->unsignedInteger('revision')->default(1);
            foreach (['scheduled_at', 'published_at', 'next_step_at', 'started_at', 'publish_requested_at'] as $name) {
                $t->dateTime($name)->nullable();
            }
            $t->string('container_id', 32)->nullable();
            $t->string('media_id', 32)->nullable()->unique();
            $t->unsignedSmallInteger('attempt')->default(0);
            $t->unsignedSmallInteger('failures')->default(0);
            $t->unsignedSmallInteger('polls')->default(0);
            $t->string('error')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['status', 'next_step_at']);
            $t->index(['instagram_account_id', 'provider', 'instagram_user_id', 'scheduled_at'], 'ig_calendar');
        });
        Schema::create('publication_assets', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('instagram_publication_id')->constrained()->cascadeOnDelete();
            $t->string('path')->unique();
            $t->dateTime('purged_at')->nullable()->index();
            $t->unsignedBigInteger('bytes');
            $t->string('kind', 8);
            $t->unsignedSmallInteger('position');
            $t->string('container_id', 32)->nullable();
            $t->boolean('ready')->default(false);
            $t->timestamps();
        });
        Schema::create('publication_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('instagram_publication_id')->constrained()->cascadeOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedInteger('attempt');
            $t->string('action', 48);
            $t->string('status', 20);
            $t->string('error')->nullable();
            $t->string('container_id', 32)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publication_events');
        Schema::dropIfExists('publication_assets');
        Schema::dropIfExists('instagram_publications');
        Schema::table('instagram_accounts', fn (Blueprint $t) => $t->dropColumn(['publishing_epoch', 'publishing_token']));
    }
};
