<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramInbox;
use App\Models\InstagramAccount;
use App\Models\InstagramMessage;
use App\Models\User;
use App\Services\Instagram\InboxSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UnifiedInboxTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/inbox/';

    private InstagramAccount $account;

    private User $admin;

    private string $token;

    private string $failure = '';

    private int $total = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'redis', 'services.instagram.version' => 'v24.0']);
        Queue::fake();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['role' => 'administrator']);
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'facebook_page_id' => '77', 'instagram_user_id' => '11', 'username' => 'demo', 'access_token' => Str::random(50), 'publishing_token' => Str::random(50), 'status' => 'connected', 'analytics_synced_at' => now()])->save();
        $this->token = Str::random(51);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v24.0/11') {
                if ($this->failure === 'invalid') {
                    return Http::response(['error' => ['code' => 190, 'message' => $this->token]], 400);
                }

                return Http::response(['id' => $this->failure === 'wrong' ? '12' : '11', 'username' => 'demo']);
            }
            if ($path === '/v24.0/me') {
                return Http::response(['id' => '77', 'instagram_business_account' => ['id' => '11']]);
            }
            if (in_array($path, ['/v24.0/11/conversations', '/v24.0/77/conversations'], true)) {
                if ($this->failure === 'denied') {
                    return Http::response(['error' => ['code' => 10]], 403);
                }
                if ($this->failure === 'race') {
                    $other = $this->account->fresh();
                    $other->setInboxCredential(null);
                    $other->save();
                }
                if ((int) $request['limit'] === 1) {
                    return Http::response(['data' => []]);
                }
                $offset = (int) ($request['after'] ?? 0);
                $data = [];
                for ($i = $offset + 1; $i <= min($offset + 50, $this->total); $i++) {
                    $data[] = ['id' => 't'.$i, 'participants' => ['data' => [['id' => '11'], ['id' => (string) (1000 + $i)]]], 'updated_time' => 1700000000 + $i];
                }
                if ($this->failure === 'duplicate' && $data) {
                    $data[] = $data[0];
                }
                $body = ['data' => $data];
                if ($this->total > $offset + 50 || $this->failure === 'loop') {
                    $body['paging'] = ['next' => 'https://graph.facebook.com/ignore?access_token=hidden', 'cursors' => ['after' => (string) ($offset + 50)]];
                    if ($offset === 100 && $this->failure === 'loop') {
                        $body['paging']['cursors']['after'] = '50';
                    }
                }

                return Http::response($body);
            }
            if (preg_match('~^/v24.0/t(\d+)/messages$~', $path, $m)) {
                if ($this->failure === 'rotate') {
                    $other = $this->account->fresh();
                    $other->setInboxCredential(Str::random(50));
                    $other->save();

                    return Http::response(['data' => [['id' => 'first']], 'paging' => ['next' => 'https://graph.facebook.com/ignore', 'cursors' => ['after' => 'next']]]);
                }
                if ($this->failure === 'limited') {
                    return Http::response([], 429, ['Retry-After' => '130']);
                }
                if ($this->failure === 'temporary') {
                    return Http::response([], 503);
                }
                if ($this->failure === 'partial' && $m[1] === '2') {
                    return Http::response(['error' => ['code' => 100]], 400);
                }
                $base = ['created_time' => 1700000000, 'from' => ['id' => (string) (1000 + $m[1])], 'to' => ['data' => [['id' => '11']]]];
                $data = [['id' => 'first', 'message' => $this->failure === 'sparse' ? '' : 'private text'] + $base];
                if ($this->failure === 'rich') {
                    $data[] = ['id' => 'second', 'shares' => ['data' => [['name' => 'secret share', 'link' => 'https://example.invalid/private']]]] + $base;
                    $data[] = ['id' => 'third', 'story' => ['id' => 'private story']] + $base;
                    $data[] = ['id' => 'fourth', 'is_unsupported' => true] + $base;
                    $data[] = ['id' => 'fifth'] + $base;
                }

                return Http::response(['data' => $data]);
            }
            if (str_starts_with($path, '/v24.0/1')) {
                return Http::response(['error' => ['code' => 230]], 403);
            }
            throw new \LogicException('Unexpected endpoint');
        });
    }

    private function connect(int $epoch = 0): void
    {
        $this->actingAs($this->admin)->postJson(self::API.'connection/connect', ['epoch' => $epoch, 'access_token' => $this->token])
            ->assertOk()->assertJsonPath('data.provider', 'unified')->assertJsonPath('data.epoch', $epoch + 1)->assertJsonPath('data.expires_at', null)->assertDontSee($this->token);
    }

    private function start(array $options = []): SyncInstagramInbox
    {
        $this->actingAs($this->admin)->postJson(self::API.'sync', $options)->assertAccepted();

        return Queue::pushed(SyncInstagramInbox::class)->last();
    }

    private function drain(SyncInstagramInbox $job, string $state = 'success'): array
    {
        for ($i = 0; $i < 220; $i++) {
            $job->handle(app(InboxSync::class));
            $next = Queue::pushed(SyncInstagramInbox::class)->last();
            if ($next === $job) {
                break;
            }
            $job = $next;
        }

        return $this->getJson(self::API.'sync-status')->assertJsonPath('data.state', $state)->assertDontSee($this->token)->json('data');
    }

    public function test_private_credential_and_empty_probe_leave_other_integrations_intact(): void
    {
        $this->connect();
        $fresh = $this->account->fresh();
        $this->assertSame($this->token, $fresh->inbox_access_token);
        $this->assertNotSame($this->token, $fresh->getRawOriginal('inbox_access_token'));
        $this->assertStringNotContainsString($this->token, $fresh->toJson());
        foreach (['access_token', 'publishing_token', 'analytics_synced_at', 'instagram_user_id', 'facebook_page_id'] as $key) {
            $this->assertSame($this->account->getRawOriginal($key), $fresh->getRawOriginal($key));
        }
        $this->getJson(self::API.'connection')->assertOk()->assertDontSee($this->token);
        $this->postJson(self::API.'connection/verify', ['epoch' => 1])->assertOk()->assertDontSee($this->token);
        $this->total = 0;
        $this->assertSame(0, $this->drain($this->start())['discovered']);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$this->token));
            $this->assertStringStartsWith('https://graph.facebook.com/v24.0/11', $request->url());
            $this->assertStringNotContainsString($this->token, $request->url());
        }
    }

    #[TestWith(['invalid', 'token_rejected'])]
    #[TestWith(['denied', 'permission_denied'])]
    #[TestWith(['wrong', 'account_mismatch'])]
    public function test_failed_replacement_preserves_credentials(string $error, string $reason): void
    {
        $this->connect();
        $this->failure = $error;
        $candidate = Str::random(49);
        $this->postJson(self::API.'connection/connect', ['epoch' => 1, 'access_token' => $candidate])->assertUnprocessable()
            ->assertJsonPath('reason', $reason)->assertDontSee($candidate)->assertDontSee($this->token);
        $this->assertSame($this->token, $this->account->fresh()->inbox_access_token);
        $this->drain($this->start(), $reason);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/77/') || str_contains($r->url(), '/me?'));
    }

    public function test_settings_are_administrator_only(): void
    {
        $this->getJson(self::API.'connection')->assertUnauthorized();
        $this->postJson(self::API.'connection/connect')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'staff']))->getJson(self::API.'connection')->assertForbidden();
        foreach (['connect', 'disconnect', 'verify'] as $action) {
            $this->postJson(self::API.'connection/'.$action)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_four_pages_and_incremental_resync(): void
    {
        $this->connect();
        $this->total = 187;
        $p = $this->drain($this->start());
        $this->assertSame([4, 187, 187, 187], [$p['pages'], $p['discovered'], $p['processed'], $p['messages_stored']]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/11/conversations?') && $r['platform'] === 'instagram' && (int) $r['limit'] === 50 && ($r['after'] ?? null) === '150');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/t187/messages?') && str_contains($r['fields'], 'shares{name,link},story,is_unsupported') && $r->hasHeader('Authorization', 'Bearer '.$this->token));
        $p = $this->drain($this->start());
        $this->assertSame([187, 0, 0], [$p['skipped'], $p['processed'], $p['messages_stored']]);
        $this->getJson(self::API.'conversations?page=8')->assertJsonCount(12, 'data')->assertJsonPath('meta.has_more', false);
        foreach (['contacts', 'conversations', 'messages'] as $table) {
            $this->assertDatabaseCount('instagram_'.$table, 187);
        }
    }

    public function test_switch_preserves_reads_history_and_context_and_invalidates_old_jobs(): void
    {
        $this->drain($this->start());
        $this->postJson(self::API.'conversations/1/read', ['through_id' => 1])->assertOk();
        $this->connect();
        $job = $this->start();
        $job->handle(app(InboxSync::class));
        $old = Queue::pushed(SyncInstagramInbox::class)->last();
        $this->assertStringNotContainsString($this->token, serialize($old));
        $this->token = Str::random(55);
        $this->connect(1);
        $before = count(Http::recorded());
        $old->handle(app(InboxSync::class));
        Http::assertSentCount($before);
        $this->postJson(self::API.'connection/disconnect', ['epoch' => 1])->assertConflict();
        $this->failure = 'rich';
        $p = $this->drain($this->start());
        $this->assertSame(['full', 1, 4], [$p['mode'], $p['processed'], $p['messages_stored']]);
        $this->assertEqualsCanonicalizing(['text', 'share', 'story', 'unsupported', 'unknown'], InstagramMessage::pluck('content_kind')->all());
        $this->assertStringNotContainsString('secret share', DB::table('instagram_messages')->where('content_kind', 'share')->value('context'));
        $this->getJson(self::API.'conversations/1/messages')->assertDontSee('secret share')->assertDontSee('private story');
        $this->failure = 'sparse';
        $this->postJson(self::API.'connection/disconnect', ['epoch' => 2])->assertOk()->assertJsonPath('data.provider', 'facebook_page');
        $this->assertNull($this->account->fresh()->inbox_access_token);
        $this->assertSame('full', $this->drain($this->start())['mode']);
        $this->assertSame('private text', InstagramMessage::find(1)->body);
        $this->assertDatabaseCount('instagram_messages', 5);
        $this->assertDatabaseCount('instagram_conversations', 1);
        $this->assertDatabaseHas('instagram_conversation_reads', ['through_id' => 1]);
    }

    #[TestWith(['limited', 130])]
    #[TestWith(['temporary', 15])]
    public function test_bounded_retry_and_interrupted_checkpoint_recovery(string $failure, int $delay): void
    {
        $this->connect();
        $this->failure = $failure;
        $this->start()->handle(app(InboxSync::class));
        Queue::pushed(SyncInstagramInbox::class)->last()->handle(app(InboxSync::class));
        $pending = Queue::pushed(SyncInstagramInbox::class)->last();
        $this->assertSame($delay, $pending->delay);
        $this->getJson(self::API.'sync-status')->assertJsonPath('data.discovered', 1)->assertJsonPath('data.processed', 0);
        $this->travel(20)->minutes();
        $this->failure = '';
        $this->getJson(self::API.'sync-status')->assertJsonPath('data.state', 'failed');
        $p = $this->drain($this->start());
        $pending->handle(app(InboxSync::class));
        $this->assertSame(1, $p['pages']);
        $this->assertDatabaseCount('instagram_messages', 1);
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'limit=50')));
    }

    public function test_duplicates_partial_thread_failure_and_cursor_loop(): void
    {
        $this->connect();
        $this->total = 3;
        $this->failure = 'partial';
        $p = $this->drain($this->start(), 'partial');
        $this->assertSame([2, 1], [$p['processed'], $p['failed']]);
        $this->assertNull($this->account->fresh()->inbox_full_synced_at);
        $this->failure = 'duplicate';
        $p = $this->drain($this->start());
        $this->assertSame([3, 3, 1], [$p['discovered'], $p['processed'], $p['messages_stored']]);
        $this->failure = 'loop';
        $this->drain($this->start(), 'failed');
        $this->assertDatabaseCount('instagram_messages', 3);
    }

    public function test_verification_reports_denial_without_changing_provider_and_can_recover(): void
    {
        $this->connect();
        $this->failure = 'denied';
        $this->postJson(self::API.'connection/verify', ['epoch' => 1])->assertUnprocessable();
        $this->getJson(self::API.'connection')->assertJsonPath('data.status', 'attention')->assertJsonPath('data.provider', 'unified');
        $this->failure = '';
        $this->postJson(self::API.'connection/verify', ['epoch' => 1])->assertOk()->assertJsonPath('data.status', 'connected');
        $this->account->refresh()->forceFill(['inbox_token_expires_at' => now()->subMinute()])->save();
        $before = count(Http::recorded());
        $this->drain($this->start(), 'token_rejected');
        Http::assertSentCount($before);
        $this->getJson(self::API.'connection')->assertJsonPath('data.status', 'expired');
    }

    public function test_concurrent_disconnect_wins_over_pending_verification(): void
    {
        $this->connect();
        $this->failure = 'race';
        $this->postJson(self::API.'connection/connect', ['epoch' => 1, 'access_token' => Str::random(48)])->assertConflict();
        $this->assertNull($this->account->fresh()->inbox_access_token);
    }

    public function test_rotation_during_message_pagination_stops_before_next_request(): void
    {
        $this->connect();
        $this->failure = 'rotate';
        $this->drain($this->start(), 'idle');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'after=next'));
        $this->assertDatabaseCount('instagram_messages', 0);
    }
}
