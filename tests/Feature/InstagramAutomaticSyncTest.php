<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramAnalytics;
use App\Jobs\SyncInstagramMedia;
use App\Models\InstagramAccount;
use App\Models\InstagramAccountInsight;
use App\Models\InstagramMedia;
use App\Models\InstagramMediaInsight;
use App\Services\Instagram\AnalyticsSync;
use App\Services\Instagram\AutomaticSync;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InstagramAutomaticSyncTest extends TestCase
{
    use RefreshDatabase;

    private InstagramAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['queue.default' => 'sync', 'services.instagram.sync.enabled' => true]);
        $this->travelTo(now('UTC')->setDate(2026, 1, 1)->setTime(2, 0));
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'instagram_user_id' => '123', 'provider' => 'facebook',
            'username' => 'studio', 'access_token' => 'test-credential', 'status' => 'connected'])->save();
    }

    private function seedPost(string $id): InstagramMedia
    {
        $post = new InstagramMedia;
        $post->forceFill(['media_id' => $id, 'kind' => 'image', 'provider' => 'facebook', 'instagram_user_id' => '123',
            'instagram_account_id' => $this->account->id, 'synced_at' => now(), 'published_at' => now()->subYear()])->save();

        return $post;
    }

    public function test_schedule_prioritizes_full_inventory_and_skips_queued_duplicates(): void
    {
        Queue::fake();
        require base_path('routes/console.php');
        $events = collect(app(Schedule::class)->events())->keyBy('description');
        $full = $events['instagram:sync-full'];
        $incremental = $events['instagram:sync-incremental'];
        $this->assertTrue($full->isDue(app()));
        $this->assertFalse($incremental->filtersPass(app()));
        $full->run(app());
        app(AutomaticSync::class)->dispatch('incremental');
        $this->travel(30)->minutes();
        $this->assertTrue($incremental->isDue(app()));
        $this->assertTrue($incremental->filtersPass(app()));

        Queue::assertPushed(SyncInstagramMedia::class, 1);
        Queue::assertPushed(SyncInstagramMedia::class, fn ($job) => ! $job->incremental);
        $this->travel(30)->minutes();
        $this->assertTrue($events['instagram:sync-insights']->isDue(app()));
        $this->travel(3)->hours();
        $this->assertTrue($events['instagram:sync-account']->isDue(app()));
        $this->seedPost('501');
        app(AutomaticSync::class)->dispatch('account');
        app(AutomaticSync::class)->dispatch('insights');
        Queue::assertPushed(SyncInstagramAnalytics::class, 1);
    }

    public function test_disabled_disconnected_expired_and_unauthorized_accounts_are_skipped(): void
    {
        Queue::fake();
        $sync = app(AutomaticSync::class);
        config(['services.instagram.sync.enabled' => false]);
        $sync->dispatch('full');
        config(['services.instagram.sync.enabled' => true]);
        foreach ([['status' => 'disconnected'], ['status' => 'connected', 'token_expires_at' => now()->subMinute()],
            ['token_expires_at' => null, 'unified_login' => true, 'inbox_access_token' => 'other', 'connection_snapshot' => ['features' => ['analytics' => 'missing_permission']]]] as $changes) {
            $this->account->forceFill($changes)->save();
            $sync->dispatch('incremental');
            $sync->dispatch('account');
        }
        Queue::assertNothingPushed();
    }

    public function test_replaced_credentials_invalidate_queued_jobs(): void
    {
        Queue::fake();
        $sync = app(AutomaticSync::class);
        $sync->dispatch('account');
        $sync->dispatch('full');
        $this->account->forceFill(['access_token' => 'replacement'])->save();
        foreach ([SyncInstagramMedia::class, SyncInstagramAnalytics::class] as $class) {
            app()->call([Queue::pushed($class)->sole(), 'handle']);
        }
        Http::assertNothingSent();
        $this->assertSame('connected', $this->account->refresh()->status);
    }

    public function test_rate_limit_blocks_both_modes_and_transient_errors_keep_connection(): void
    {
        Http::fakeSequence()->push([], 429, ['Retry-After' => '120'])->push([], 503);
        $sync = app(AutomaticSync::class);
        $sync->dispatch('incremental');
        $this->travel(90)->seconds();
        $sync->dispatch('account');
        Http::assertSentCount(1);
        $this->travel(31)->seconds();
        $sync->dispatch('full');
        Http::assertSentCount(2);
        $this->assertSame('connected', $this->account->refresh()->status);
    }

    public function test_queued_analytics_respects_a_later_media_cooldown(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response([], 429)]);
        $sync = app(AutomaticSync::class);
        $sync->dispatch('account');
        $sync->dispatch('full');
        app()->call([Queue::pushed(SyncInstagramMedia::class)->sole(), 'handle']);
        app()->call([Queue::pushed(SyncInstagramAnalytics::class)->sole(), 'handle']);
        Http::assertSentCount(1);
        $this->assertSame('connected', $this->account->refresh()->status);
    }

    public function test_incremental_stops_at_known_page_and_full_confirms_deletions(): void
    {
        $post = $this->seedPost('501');
        Http::fakeSequence()->push(['data' => [['id' => '501', 'media_type' => 'IMAGE']], 'paging' => ['next' => 'next', 'cursors' => ['after' => 'abc']]])
            ->push(['data' => []])->push(['id' => '123', 'media_count' => 0]);
        $sync = app(AutomaticSync::class);
        $sync->dispatch('incremental');
        Http::assertSentCount(1);
        $this->assertNull($post->refresh()->unavailable_at);
        $sync->dispatch('full');
        Http::assertSentCount(3);
        $this->assertNotNull($post->refresh()->unavailable_at);
    }

    public function test_account_sync_uses_seven_complete_utc_days_and_provider_period_totals(): void
    {
        $this->seedPost('501');
        Http::fake(function (Request $request) {
            if (! str_contains($request->url(), '/insights?')) {
                return Http::response(['id' => '123', 'username' => 'studio', 'followers_count' => 150]);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $value = $query['until'] - $query['since'] === 86399 ? 9 : ((int) $query['until'] === today('UTC')->timestamp - 1 ? 40 : 32);

            return Http::response(['data' => [['name' => 'reach', 'total_value' => ['value' => $value]]]]);
        });
        app(AutomaticSync::class)->dispatch('account');
        Http::assertSentCount(19);
        $reach = InstagramAccountInsight::where('metric', 'reach');
        $this->assertSame(40, (clone $reach)->where('aggregation', 'period')->where('start_date', '2025-12-25')->where('end_date', '2025-12-31')->sole()->value);
        $this->assertSame(32, (clone $reach)->where('aggregation', 'period')->where('start_date', '2025-12-18')->where('end_date', '2025-12-24')->sole()->value);
        $this->assertSame(7, $reach->where('aggregation', 'daily')->where('value', 9)->count());
        $this->assertNull($this->account->refresh()->analytics_synced_at);
        $this->assertSame('idle', app(AnalyticsSync::class)->status($this->account)['state']);
    }

    public function test_account_budget_counts_profile_fallback_and_metric_splits_across_jobs(): void
    {
        $this->account->forceFill(['unified_login' => true, 'inbox_access_token' => 'unified-credential',
            'connection_snapshot' => ['features' => ['analytics' => 'available']]])->save();
        $previous = new InstagramAccountInsight;
        $previous->forceFill(['instagram_account_id' => $this->account->id, 'provider' => 'facebook', 'instagram_user_id' => '123',
            'aggregation' => 'daily', 'start_date' => '2025-12-31', 'end_date' => '2025-12-31', 'metric' => 'reach',
            'value' => 42, 'synced_at' => now()->subDay()])->save();

        Queue::fake();
        Http::fake(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            if (($query['fields'] ?? null) === 'id,username') {
                return Http::response(['id' => '123', 'username' => 'studio']);
            }
            if (! isset($query['metric']) || str_contains($query['metric'], ',')) {
                return Http::response(['error' => ['code' => 100]], 400);
            }

            return Http::response(['data' => [['name' => $query['metric'], 'total_value' => ['value' => 7]]]]);
        });
        app(AutomaticSync::class)->dispatch('account');
        $first = Queue::pushed(SyncInstagramAnalytics::class)->sole();
        for ($step = 0; $step < 30; $step++) {
            $job = Queue::pushed(SyncInstagramAnalytics::class)->get($step);
            if (! $job) {
                break;
            }
            $job->handle(app(AnalyticsSync::class));
        }

        Http::assertSentCount(30);
        $status = Cache::get($first->statusKey());
        $this->assertSame('partial', $status['state']);
        $this->assertContains('request_budget_exhausted', $status['unavailable']);
        $this->assertFalse(Cache::has($first->key.':work'));
        $this->assertSame(42, $previous->refresh()->value);
        $this->assertSame('connected', $this->account->refresh()->status);
    }

    public function test_media_budget_rotates_and_retains_previous_observations(): void
    {
        config(['services.instagram.sync.budget' => 1]);
        $post = $this->seedPost('501');
        $this->seedPost('502');
        $this->seedPost('503');
        $insight = new InstagramMediaInsight;
        $insight->forceFill(['instagram_media_id' => $post->id, 'reach' => 12, 'synced_at' => now()->subDays(31),
            'observations' => ['reach' => now()->subDays(31)->toISOString()]])->save();
        Http::fakeSequence()->push(['data' => [['name' => 'views', 'values' => [['value' => 7]]]]])
            ->push(['error' => ['code' => 100]], 400)->push(['data' => []]);
        $sync = app(AutomaticSync::class);
        foreach (['501', '502', '503'] as $index => $id) {
            $sync->dispatch('insights');
            Http::assertSentCount($index + 1);
            Http::assertSent(fn (Request $request) => str_contains($request->url(), "/$id/insights?"));
            $this->travel(1)->day();
        }
        $this->assertSame(12, $insight->refresh()->reach);
        $this->assertSame(7, $insight->views);
    }
}
