<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_accounts', fn (Blueprint $t) => $t->timestamp('analytics_synced_at')->nullable());
        Schema::create('instagram_account_insights', function (Blueprint $t) {
            $scope = $this->scope($t);
            $t->date('start_date');
            $t->date('end_date');
            $t->string('aggregation', 20);
            $t->string('metric', 48);
            $t->unsignedBigInteger('value')->nullable();
            $t->unique([...$scope, 'aggregation', 'start_date', 'end_date', 'metric'], 'ig_period_identity');
        });
        Schema::create('instagram_follower_snapshots', function (Blueprint $t) {
            $scope = $this->scope($t);
            $t->date('day');
            $t->unsignedBigInteger('followers')->nullable();
            $t->unique([...$scope, 'day'], 'ig_follower_day');
        });
        Schema::create('instagram_audience_snapshots', function (Blueprint $t) {
            $scope = $this->scope($t);
            $t->date('day');
            $t->string('dimension', 16);
            $t->string('timeframe', 24);
            $t->json('buckets')->nullable();
            $t->unique([...$scope, 'dimension', 'day'], 'ig_audience_day');
        });
        Schema::create('instagram_media_insights', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instagram_media_id')->unique()->constrained('instagram_media')->cascadeOnDelete();
            $t->string('aggregation', 16)->default('lifetime');
            $t->string('timezone', 16)->default('UTC');
            foreach (['views', 'reach', 'likes', 'comments', 'shares', 'saved', 'total_interactions', 'ig_reels_video_view_total_time', 'ig_reels_avg_watch_time'] as $name) {
                $t->unsignedBigInteger($name)->nullable();
            }
            $t->json('observations');
            $t->timestamp('synced_at');
        });
    }

    private function scope(Blueprint $t): array
    {
        $t->id();
        $t->foreignId('instagram_account_id')->constrained()->cascadeOnDelete();
        $t->string('provider', 16);
        $t->string('instagram_user_id', 32);
        $t->string('timezone', 16)->default('UTC');
        $t->timestamp('synced_at');

        return ['instagram_account_id', 'provider', 'instagram_user_id'];
    }

    public function down(): void
    {
        foreach (['media_insights', 'audience_snapshots', 'follower_snapshots', 'account_insights'] as $name) {
            Schema::dropIfExists('instagram_'.$name);
        }
        Schema::table('instagram_accounts', fn (Blueprint $t) => $t->dropColumn('analytics_synced_at'));
    }
};
