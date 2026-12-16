<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramAnalytics;
use App\Models\InstagramAccount;
use App\Models\InstagramAccountInsight;
use App\Models\InstagramFollowerSnapshot;
use App\Models\InstagramMedia;
use App\Models\User;
use App\Services\Instagram\AnalyticsSync;
use App\Services\Instagram\InsightRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstagramAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/analytics/';

    private InstagramAccount $a;

    private string $token;

    private string $fault = '';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['sanctum.stateful' => ['localhost:4200'], 'services.instagram.version' => 'v24.0', 'queue.default' => 'sync']);
        $this->withHeader('Origin', 'http://localhost:4200');
        $this->freezeSecond();
        $this->token = Str::random(50);
        $this->a = new InstagramAccount;
        $this->a->forceFill(['slot' => 'primary', 'instagram_user_id' => '123', 'provider' => 'facebook', 'username' => 'atelier', 'access_token' => $this->token, 'status' => 'connected'])->save();
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        Http::fake(function (Request $req) {
            if (! str_contains($req->url(), '/insights?')) {
                return Http::response(['id' => '123', 'user_id' => '123', 'username' => 'atelier', 'followers_count' => $this->fault === 'small' ? 40 : 150]);
            }
            parse_str(parse_url($req->url(), PHP_URL_QUERY), $query);
            $names = explode(',', $query['metric']);
            $rows = [];
            foreach ($names as $name) {
                if ($this->fault === 'bad' && $name === 'profile_links_taps') {
                    return Http::response(['error' => ['message' => $this->token, 'code' => 100]], 400);
                }
                if ($this->fault === 'missing' && $name === 'views') {
                    continue;
                }
                if ($this->fault === 'expired') {
                    return Http::response(['error' => ['code' => 190, 'error_subcode' => 463, 'message' => $this->token]], 400);
                }
                if (is_numeric($this->fault)) {
                    return Http::response(['error' => ['code' => (int) $this->fault, 'message' => $this->token]], 400);
                }
                $row = ['name' => $name];
                if (isset($query['breakdown'])) {
                    $key = $query['breakdown'];
                    $results = $key === 'follow_type' ? ['FOLLOWER' => 5, 'NON_FOLLOWER' => 2] : ['Group' => 42];
                    foreach ($results as $label => $value) {
                        $row['total_value']['breakdowns'][0]['dimension_keys'] = [$key];
                        $row['total_value']['breakdowns'][0]['results'][] = ['dimension_values' => [$label], 'value' => $value];
                    }
                } elseif ($name === 'online_followers') {
                    $row['values'] = [['value' => ['12' => 7]]];
                } elseif ($query['period'] === 'lifetime') {
                    $row['values'] = [['value' => 0]];
                } else {
                    $row['total_value']['value'] = $query['until'] - $query['since'] === 86399 ? 9 : ((int) $query['until'] === today()->timestamp - 1 ? 40 : 32);
                }
                $rows[] = $row;
            }

            return Http::response(['data' => $rows, 'paging' => ['next' => 'https://example.invalid/?access_token='.$this->token]]);
        });
    }

    private function sync(string $state = 'success'): void
    {
        $this->postJson(self::API.'sync', ['days' => 7])->assertAccepted()->assertJsonPath('data.state', $state)->assertDontSee($this->token);
    }

    private function seedPost(string $kind, string $id): void
    {
        (new InstagramMedia)->forceFill(['media_id' => $id, 'kind' => $kind, 'provider' => $this->a->provider, 'instagram_user_id' => '123', 'instagram_account_id' => $this->a->id, 'synced_at' => now()])->save();
    }

    public function test_totals_are_provider_values_with_separate_daily_series_and_snapshots(): void
    {
        $this->a->setInboxCredential(Str::random(50));
        $this->a->save();
        $this->admin();
        $this->sync();
        $this->getJson(self::API.'overview')->assertOk()->assertJsonPath('data.current.values.reach', 40)->assertJsonPath('data.prior.values.reach', 32)
            ->assertJsonPath('data.series.0.reach', 9)->assertJsonPath('data.current.values.net_growth', 3)->assertJsonCount(7, 'data.series')
            ->assertJsonPath('data.series.0.followers', null)->assertJsonPath('data.followers', 150)->assertDontSee($this->token);
        $this->getJson(self::API.'audience')->assertJsonPath('data.age.buckets.Group', 42)->assertJsonPath('data.hour.buckets.12', 7);
        $count = InstagramAccountInsight::count();
        $this->sync();
        $this->assertSame($count, InstagramAccountInsight::count());
        $this->assertSame(1, InstagramFollowerSnapshot::count());
        $this->travel(1)->day();
        $this->sync();
        $this->assertSame(2, InstagramFollowerSnapshot::count());
        foreach (Http::recorded() as [$r]) {
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer '.$this->token));
            $this->assertStringStartsWith('https://graph.facebook.com/v24.0/123', $r->url());
            $this->assertStringNotContainsString($this->token, $r->url());
        }
    }

    public function test_instagram_login_media_compatibility_and_account_isolation(): void
    {
        $this->admin();
        $this->a->provider = 'instagram';
        $this->a->save();
        $this->seedPost('image', '222');
        $this->seedPost('reel', '333');
        $this->sync();
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.instagram.com/v24.0/222/insights?') && ! str_contains($r->url(), 'watch_time'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.instagram.com/v24.0/333/insights?') && str_contains($r->url(), 'watch_time'));
        $this->getJson(self::API.'media/333')->assertJsonPath('data.metrics.ig_reels_avg_watch_time', 0);
        $this->getJson(self::API.'content?sort=saved&type=image')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.metrics.ig_reels_avg_watch_time');
        $this->a->instagram_user_id = '456';
        $this->a->save();
        $this->getJson(self::API.'media/333')->assertNotFound();
        $this->getJson(self::API.'overview')->assertJsonPath('data.current.values.reach', null);
        $this->getJson(self::API.'audience')->assertJsonPath('data.city', null);
    }

    public function test_metric_rejection_isolated_and_missing_fields_preserve_previous_observations(): void
    {
        $this->admin();
        $this->fault = 'bad';
        $this->sync('partial');
        $this->getJson(self::API.'overview')->assertJsonPath('data.current.values.views', 40)->assertJsonPath('data.current.values.profile_links_taps', null);
        $this->fault = 'missing';
        $this->sync('partial');
        $this->getJson(self::API.'overview')->assertJsonPath('data.current.values.views', 40);
    }

    public function test_rate_limit_permission_and_revocation_are_distinct(): void
    {
        $this->admin();
        $this->fault = '80002';
        $this->sync('rate_limited');
        $this->fault = '10';
        $this->sync('permission_denied');
        $this->assertSame('connected', $this->a->refresh()->status);
        $this->fault = '190';
        $this->sync('revoked');
        $this->assertSame('revoked', $this->a->refresh()->status);
    }

    public function test_protection_filters_and_ranges(): void
    {
        $this->getJson(self::API.'overview')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->postJson(self::API.'sync')->assertForbidden();
        foreach ([14, 30] as $days) {
            $this->getJson(self::API.'overview?days='.$days)->assertJsonCount($days, 'data.series');
        }
        foreach (['overview?days=10', 'overview?from=2020-01-01&to=2020-01-02', 'overview?from='.today()->subDays(32)->toDateString().'&to='.today()->subDay()->toDateString(), 'content?sort=bad', 'content?type=bad', 'overview?metric=bad'] as $url) {
            $this->getJson(self::API.$url)->assertUnprocessable();
        }
        $this->assertNull(InsightRegistry::previous(today()->subDays(90)->toDateString(), today()->subDays(89)->toDateString()));
        Http::assertNothingSent();
    }

    public function test_queue_is_locked_and_credential_free(): void
    {
        $this->admin();
        Queue::fake();
        $this->sync('queued');
        $this->postJson(self::API.'sync')->assertConflict();
        Queue::assertPushed(SyncInstagramAnalytics::class, fn ($job) => ! str_contains(serialize($job), $this->token));
    }

    public function test_small_audience_suppresses_restricted_requests_and_retired_metrics(): void
    {
        $this->admin();
        $this->fault = 'small';
        $this->sync('partial');
        Http::assertNotSent(fn (Request $r) => preg_match('/follows_and_unfollows|follower_demographics|online_followers|profile_views/', $r->url()) === 1);
        $this->getJson(self::API.'overview')->assertJsonPath('data.current.values.profile_views', null)->assertJsonPath('data.current.values.net_growth', null);
    }

    public function test_custom_window_uses_inclusive_seconds_and_failed_retry_keeps_success_time(): void
    {
        $this->admin();
        $day = today()->subDays(5);
        $range = ['from' => $day->toDateString(), 'to' => $day->toDateString()];
        $this->postJson(self::API.'sync', $range)->assertAccepted()->assertJsonPath('data.state', 'success');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'since='.$day->timestamp) && str_contains($r->url(), 'until='.$day->copy()->endOfDay()->timestamp));
        $stamp = $this->a->refresh()->analytics_synced_at;
        $this->travel(5)->minutes();
        $this->fault = '80002';
        $this->sync('rate_limited');
        $this->assertTrue($stamp->equalTo($this->a->refresh()->analytics_synced_at));
    }

    public function test_queue_advances_in_bounded_steps_and_stops_after_reconnection(): void
    {
        $this->admin();
        config(['queue.default' => 'redis']);
        Queue::fake();
        $this->sync('queued');
        $job = Queue::pushed(SyncInstagramAnalytics::class)->first();
        $job->handle(app(AnalyticsSync::class));
        Http::assertSentCount(4);
        Queue::assertPushed(SyncInstagramAnalytics::class, 2);
        $this->a->access_token = Str::random(50);
        $this->a->save();
        Queue::pushed(SyncInstagramAnalytics::class)->last()->handle(app(AnalyticsSync::class));
        Http::assertSentCount(4);
    }

    public function test_expired_token_stops_sync_and_unknown_filters_are_rejected(): void
    {
        $this->admin();
        $this->getJson(self::API.'audience?account=456')->assertUnprocessable();
        $this->fault = 'expired';
        $this->sync('expired');
        $this->postJson(self::API.'sync')->assertConflict();
        $this->assertSame('expired', $this->a->refresh()->status);
    }
}
