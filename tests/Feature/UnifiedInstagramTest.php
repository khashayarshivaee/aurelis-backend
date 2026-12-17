<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramAnalytics;
use App\Jobs\SyncInstagramInbox;
use App\Jobs\SyncInstagramMedia;
use App\Models\InstagramAccount;
use App\Models\InstagramFollowerSnapshot;
use App\Models\User;
use App\Services\Instagram\AnalyticsSync;
use App\Services\Instagram\InboxSync;
use App\Services\Instagram\InsightStore;
use App\Services\Instagram\MediaSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UnifiedInstagramTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/';

    private const CONNECTION = self::API.'connection/';

    private string $token;

    private string $fault = '';

    private bool $analytics = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'redis', 'services.instagram.version' => 'v24.0']);
        Queue::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->token = Str::random(60);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v24.0/11') {
                if ($this->fault === 'race') {
                    InstagramAccount::query()->increment('connection_epoch');
                }

                return match ($this->fault) {
                    'revoked' => Http::response(['error' => ['code' => 190, 'error_subcode' => 460, 'message' => $this->token]], 400),
                    'temporary' => Http::response([], 503),
                    'limit' => Http::response([], 429),
                    default => Http::response(['id' => $this->fault === 'wrong' ? '12' : '11', 'username' => 'studio', 'followers_count' => 8]),
                };
            }
            if ($path === '/v24.0/me/permissions') {
                if (! isset($request['after']) || $this->fault === 'loop') {
                    return Http::response(['data' => [['permission' => 'instagram_basic', 'status' => 'granted']], 'paging' => ['next' => 'https://graph.facebook.com/ignore?access_token=secret', 'cursors' => ['after' => 'second']]]);
                }
                $grants = ['instagram_content_publish', 'instagram_manage_messages', 'instagram_manage_comments'];
                if ($this->analytics) {
                    $grants[] = 'instagram_manage_insights';
                }

                return Http::response(['data' => array_map(fn ($grant) => ['permission' => $grant, 'status' => 'granted'], $grants)]);
            }
            if ($path === '/v24.0/11/insights') {
                return $this->fault === 'denied' ? Http::response(['error' => ['code' => 10]], 400) : Http::response(['data' => [['name' => 'reach']]]);
            }
            if ($path === '/v24.0/11/media') {
                if ($this->fault === 'sparse') {
                    return Http::response(['data' => [['id' => '9', 'media_type' => 'IMAGE']]]);
                }

                return Http::response(['data' => [['id' => '9', 'media_type' => 'IMAGE', 'caption' => 'A']]]);
            }
            if ($path === '/v24.0/11/conversations') {
                return Http::response(['data' => [['id' => 'thread', 'updated_time' => 1700000000, 'participants' => ['data' => [['id' => '11'], ['id' => '22']]]]]]);
            }
            if ($path === '/v24.0/thread/messages') {
                return Http::response(['data' => [['id' => 'old', 'created_time' => 1700000000, 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'message' => 'Test']]]);
            }
            if ($path === '/v24.0/22') {
                return Http::response(['error' => ['code' => 230]], 403);
            }
            throw new \LogicException('Unexpected request');
        });
    }

    private function legacy(): InstagramAccount
    {
        $a = new InstagramAccount;
        $a->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'facebook_page_id' => '77', 'instagram_user_id' => '11', 'username' => 'studio', 'biography' => 'Original', 'status' => 'revoked', 'access_token' => Str::random(40), 'publishing_token' => Str::random(44), 'analytics_synced_at' => now()->subDay()]);
        $a->setInboxCredential($this->token);
        $a->save();

        return $a->refresh();
    }

    private function connect(int $epoch = 0): array
    {
        return $this->postJson(self::CONNECTION.'connect', ['access_token' => $this->token, 'instagram_user_id' => '11', 'epoch' => $epoch])->assertSuccessful()->assertDontSee($this->token)->assertJsonPath('data.method', 'unified')->json('data');
    }

    private function syncInbox(): void
    {
        $this->postJson(self::API.'inbox/sync', ['mode' => 'full'])->assertAccepted();
        for ($i = 0; $i < 2; $i++) {
            Queue::pushed(SyncInstagramInbox::class)->last()->handle(app(InboxSync::class));
        }
        $this->getJson(self::API.'inbox/sync-status')->assertJsonPath('data.state', 'success');
    }

    public function test_explicit_promotion_preserves_scope_reads_history_and_encrypted_credential(): void
    {
        $a = $this->legacy();
        (new InstagramFollowerSnapshot)->forceFill(InsightStore::scope($a) + ['day' => today()->subDay(), 'followers' => 37, 'synced_at' => now()->subDay()])->save();
        $this->syncInbox();
        $this->postJson(self::API.'inbox/conversations/1/read', ['through_id' => 1])->assertOk();
        $this->getJson(self::API.'status')->assertJsonPath('data.can_promote', true);
        $preview = $this->postJson(self::CONNECTION.'promotion', ['epoch' => 0])->assertOk()->assertDontSee($this->token)->assertJsonPath('data.capabilities.analytics', 'missing_permission')->json('data');
        $this->assertFalse($a->fresh()->unified_login);
        $params = ['epoch' => 0, 'confirmation' => $preview['confirmation']];
        $this->postJson(self::CONNECTION.'promotion', $params)->assertUnprocessable();
        $this->postJson(self::CONNECTION.'promotion', $params + ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'connected')->assertJsonPath('data.biography', 'Original');
        $fresh = $a->fresh();
        $this->assertSame($a->inboxScope(), $fresh->inboxScope());
        foreach (['access_token', 'inbox_access_token', 'publishing_token', 'publishing_epoch', 'analytics_synced_at'] as $field) {
            $this->assertSame($a->getRawOriginal($field), $fresh->getRawOriginal($field));
        }
        $this->syncInbox();
        foreach (['contacts', 'conversations', 'messages', 'conversation_reads'] as $table) {
            $this->assertDatabaseCount('instagram_'.$table, 1);
        }
        $this->getJson(self::API.'inbox/conversations/1')->assertJsonPath('data.unread_count', 0);
        $this->postJson(self::API.'inbox/connection/disconnect', ['epoch' => 1])->assertConflict();
        $this->getJson(self::API.'analytics/overview')->assertJsonPath('data.followers', 37);
        $this->getJson(self::API.'analytics/sync-status')->assertJsonPath('data.last_synced_at', $a->analytics_synced_at->toISOString());
        $this->postJson(self::API.'analytics/sync')->assertConflict();
        foreach (Http::recorded() as [$r]) {
            $this->assertSame('GET', $r->method());
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer '.$this->token));
            $this->assertStringNotContainsString('access_token', $r->url());
            $this->assertStringStartsWith('https://graph.facebook.com/v24.0/', $r->url());
        }
    }

    #[TestWith(['wrong', 422])]
    #[TestWith(['temporary', 503])]
    #[TestWith(['limit', 429])]
    #[TestWith(['revoked', 422])]
    #[TestWith(['loop', 503])]
    public function test_failed_preview_cannot_replace_the_existing_inbox(string $fault, int $code): void
    {
        $a = $this->legacy();
        $this->fault = $fault;
        $this->postJson(self::CONNECTION.'promotion', ['epoch' => 0])->assertStatus($code)->assertDontSee($this->token);
        $this->assertFalse($a->refresh()->unified_login);
        $this->assertSame($this->token, $a->inbox_access_token);
        $this->assertTrue($a->inboxReady());
    }

    public function test_new_connection_media_and_analytics_permission_recovery(): void
    {
        $data = $this->connect();
        $this->assertSame('granted', $data['capabilities']['comments']);
        $this->assertSame('granted', $data['capabilities']['publishing']);
        $this->assertSame('missing_permission', $data['capabilities']['analytics']);
        $a = InstagramAccount::sole();
        $this->assertNotSame($this->token, $a->getRawOriginal('inbox_access_token'));
        $this->assertStringNotContainsString($this->token, $a->toJson());
        $this->syncInbox();
        $this->postJson(self::API.'media/sync')->assertAccepted();
        Queue::pushed(SyncInstagramMedia::class)->last()->handle(app(MediaSync::class));
        $this->assertDatabaseHas('instagram_media', ['media_id' => '9']);
        $this->fault = 'sparse';
        $this->postJson(self::API.'media/sync')->assertAccepted();
        Queue::pushed(SyncInstagramMedia::class)->last()->handle(app(MediaSync::class));
        $this->assertDatabaseHas('instagram_media', ['media_id' => '9', 'caption' => 'A']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/insights'));
        $this->analytics = true;
        $this->fault = 'denied';
        $this->postJson(self::CONNECTION.'verify', ['epoch' => 1])->assertJsonPath('data.capabilities.analytics', 'missing_permission')->assertJsonPath('data.status', 'connected');
        $this->fault = '';
        $this->postJson(self::CONNECTION.'verify', ['epoch' => 1])->assertJsonPath('data.capabilities.analytics', 'available');
        $this->postJson(self::API.'analytics/sync')->assertAccepted();
    }

    public function test_rotation_races_disconnect_and_stale_jobs(): void
    {
        $this->connect();
        $this->postJson(self::API.'media/sync')->assertAccepted();
        $this->postJson(self::API.'inbox/sync')->assertAccepted();
        $old = $this->token;
        $this->token = Str::random(50);
        $this->fault = 'wrong';
        $this->postJson(self::CONNECTION.'connect', ['access_token' => $this->token, 'instagram_user_id' => '11', 'epoch' => 1])->assertUnprocessable();
        $this->assertSame($old, InstagramAccount::sole()->inbox_access_token);
        $this->fault = '';
        $this->connect(1);
        $this->assertSame($this->token, InstagramAccount::sole()->inbox_access_token);
        $before = count(Http::recorded());
        Queue::pushed(SyncInstagramMedia::class)->last()->handle(app(MediaSync::class));
        Queue::pushed(SyncInstagramInbox::class)->last()->handle(app(InboxSync::class));
        Http::assertSentCount($before);
        $this->fault = 'race';
        $this->postJson(self::CONNECTION.'connect', ['access_token' => $old, 'instagram_user_id' => '11', 'epoch' => 2])->assertConflict();
        $this->postJson(self::CONNECTION.'disconnect', ['epoch' => 3])->assertUnprocessable();
        $this->postJson(self::CONNECTION.'disconnect', ['epoch' => 3, 'confirmed' => true])->assertJsonPath('data.status', 'disconnected');
        $this->assertNull(InstagramAccount::sole()->inbox_access_token);
        $this->postJson(self::API.'inbox/sync')->assertConflict();
    }

    public function test_background_insights_denial_blocks_only_refresh_until_reverified(): void
    {
        $this->analytics = true;
        $this->connect();
        $this->fault = 'denied';
        $this->postJson(self::API.'analytics/sync')->assertAccepted();
        for ($step = 0; $step < 4; $step++) {
            $job = Queue::pushed(SyncInstagramAnalytics::class)->last();
            $job->handle(app(AnalyticsSync::class));
            if (Queue::pushed(SyncInstagramAnalytics::class)->last() === $job) {
                break;
            }
        }
        $this->getJson(self::API.'status')->assertJsonPath('data.status', 'connected')->assertJsonPath('data.capabilities.analytics', 'missing_permission')->assertJsonPath('data.capabilities.inbox', 'available');
        $this->postJson(self::API.'analytics/sync')->assertConflict();
        $this->fault = '';
        $this->postJson(self::CONNECTION.'verify', ['epoch' => 1])->assertJsonPath('data.capabilities.analytics', 'available');
    }

    public function test_rejected_active_unified_token_never_falls_back_to_page_access(): void
    {
        $this->legacy();
        $this->connect();
        $this->fault = 'revoked';
        $this->postJson(self::CONNECTION.'verify', ['epoch' => 1])->assertUnprocessable()->assertDontSee($this->token);
        $this->getJson(self::API.'status')->assertJsonPath('data.method', 'unified')->assertJsonPath('data.status', 'revoked');
        $this->postJson(self::API.'media/sync')->assertConflict();
        Http::assertNotSent(fn ($r) => ! $r->hasHeader('Authorization', 'Bearer '.$this->token));
    }

    public function test_only_active_administrators_can_manage_access(): void
    {
        config(['sanctum.stateful' => ['localhost:4200']]);
        $this->withHeader('Origin', 'http://localhost:4200');
        foreach ([['role' => 'staff'], ['role' => 'administrator', 'is_active' => false]] as $attributes) {
            $user = User::factory()->create($attributes);
            foreach (['connect', 'verify', 'promotion', 'disconnect'] as $action) {
                $this->actingAs($user)->postJson(self::CONNECTION.$action)->assertForbidden();
            }
        }
        Http::assertNothingSent();
    }
}
