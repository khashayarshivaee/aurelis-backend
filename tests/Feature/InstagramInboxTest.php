<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramInbox;
use App\Models\InstagramAccount;
use App\Models\InstagramContact;
use App\Models\User;
use App\Services\Instagram\InboxSync;
use App\Services\Instagram\MetaCdn;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InstagramInboxTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/inbox/';

    private InstagramAccount $a;

    private User $admin;

    private string $failure = '';

    private int $calls = 0;

    private array $participant = ['id' => '22', 'username' => 'fiction'];

    private array $overrides = [];

    private bool $fiveMessages = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.instagram.version' => 'v24.0', 'queue.default' => 'redis']);
        Queue::fake();
        Http::preventStrayRequests();
        $this->a = new InstagramAccount;
        $this->a->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'facebook_page_id' => '77', 'instagram_user_id' => '11', 'username' => 'demo', 'access_token' => Str::random(52), 'publishing_token' => Str::random(52), 'status' => 'connected'])->save();
        $this->admin = User::factory()->create(['role' => 'administrator']);
        Http::fake(function ($r) {
            $this->calls++;
            $path = parse_url($r->url(), PHP_URL_PATH);
            $after = $r['after'] ?? null;
            if (isset($this->overrides[$path])) {
                [$body, $status] = $this->overrides[$path];

                return Http::response($body, $status);
            }
            if ($this->failure === 'timeout') {
                throw new ConnectionException('private');
            }
            if ($this->failure === 'expired') {
                return Http::response(['error' => ['code' => 190, 'message' => 'secret diagnostic']], 400);
            }
            if ($this->failure === 'denied') {
                return Http::response(['error' => ['code' => 10]], 403);
            }
            if ($this->failure === 'limited') {
                return Http::response([], 429);
            }
            if ($path === '/v24.0/me') {
                return Http::response(['id' => '77', 'instagram_business_account' => ['id' => $this->failure === 'identity' ? '99' : '11']]);
            }
            $row = ['id' => 't_123', 'updated_time' => '2026-01-03T11:00:00+0400', 'participants' => ['data' => [['id' => '11'], $this->participant]]];
            $paging = ['next' => 'https://graph.facebook.com/ignore?access_token=secret', 'cursors' => ['after' => 'next_1']];
            if ($path === '/v24.0/77/conversations') {
                if ($this->failure === 'host') {
                    $paging['next'] = 'https://example.invalid/';
                }
                if ($this->failure === 'empty') {
                    return Http::response(['data' => []]);
                }
                if ($after) {
                    return $this->failure === 'partial' ? Http::response([], 503) : Http::response(['data' => []]);
                }

                return Http::response(['data' => [$row], 'paging' => $paging]);
            }
            if ($path === '/v24.0/t_123') {
                return Http::response($row);
            }
            if ($path === '/v24.0/t_123/messages') {
                if ($this->failure === 'window') {
                    $items = [];
                    foreach (range(20, 1) as $n) {
                        $items[] = ['id' => 'm_'.$n, 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'created_time' => 1700000000 + $n, 'message' => 'message '.$n];
                    }

                    return Http::response(['data' => $items, 'paging' => $paging]);
                }
                if ($after && $this->failure === 'broken') {
                    return Http::response(['data' => [], 'partial' => true]);
                }
                if ($after && $this->failure === 'foreign') {
                    return Http::response(['data' => [['id' => 'm_foreign', 'from' => ['id' => '88'], 'to' => ['data' => [['id' => '11']]], 'created_time' => 1700000000]]]);
                }

                if ($after) {
                    return Http::response(['data' => [['id' => 'm_old', 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'created_time' => '2026-01-02T12:00:00+0400', 'message' => 'Hello مرحبا سلام 💎', 'attachments' => ['data' => [['id' => 'a1', 'image_data' => ['width' => 320, 'url' => 'https://a.fbcdn.net/private']], ['id' => 'a2', 'video_data' => ['url' => 'signed-private']]]]]]]);
                }

                $latest = ['id' => 'm_new', 'from' => ['id' => '11'], 'to' => ['data' => [['id' => '22']]], 'created_time' => $row['updated_time'], 'message' => 'Thanks 💍'];
                $items = [$latest];
                if ($this->fiveMessages) {
                    foreach ([3, 2, 1] as $n) {
                        $items[] = ['id' => 'm_'.$n, 'created_time' => "2026-01-03T10:0{$n}:00+0400"] + $latest;
                    }
                }

                return Http::response(['data' => $items, 'paging' => $paging]);
            }
            if ($path === '/v24.0/22') {
                if ($this->failure === 'switch') {
                    $this->a->forceFill(['facebook_page_id' => '88'])->save();
                }
                if ($this->failure === 'missing') {
                    return Http::response(['error' => ['code' => 100]], 400);
                }

                return Http::response(['id' => '22', 'name' => 'Fictional Customer', 'profile_pic' => 'https://a.fbcdn.net/avatar?signature=private']);
            }
            throw new \LogicException('Unexpected endpoint');
        });
    }

    private function requestSync(array $input = []): SyncInstagramInbox
    {
        $this->actingAs($this->admin)->postJson(self::API.'sync', $input)->assertAccepted()->assertJsonPath('data.state', 'queued');

        return Queue::pushed(SyncInstagramInbox::class)->last();
    }

    private function runSync(array $input = [], string $state = 'success'): void
    {
        $job = $this->requestSync($input);
        for ($i = 0; $i < 10; $i++) {
            $job->handle(app(InboxSync::class));
            $last = Queue::pushed(SyncInstagramInbox::class)->last();
            if ($last === $job) {
                break;
            }
            $job = $last;
        }
        $this->getJson(self::API.'sync-status')->assertOk()->assertJsonPath('data.state', $state)->assertDontSee('secret diagnostic')->assertDontSee($this->a->access_token);
    }

    public function test_encrypted_jobs_round_trip_through_local_database_queue(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
        Queue::swap(Queue::getFacadeRoot()->queue);
        $this->actingAs($this->admin)->postJson(self::API.'sync')->assertAccepted();
        Http::assertNothingSent();
        foreach (range(1, 3) as $step) {
            $job = Queue::pop();
            $this->assertNotNull($job);
            $payload = $job->getRawBody();
            foreach ([$this->a->access_token, 'next_1', 'Hello', 't_123'] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, $payload);
            }
            $job->fire();
        }
        $this->getJson(self::API.'sync-status')->assertJsonPath('data.state', 'success');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    public function test_admin_only_and_async(): void
    {
        $this->getJson(self::API.'conversations')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'staff']))->getJson(self::API.'conversations')->assertForbidden();
        $this->postJson(self::API.'sync')->assertForbidden();
        $this->actingAs($this->admin);
        config(['queue.default' => 'sync']);
        $this->postJson(self::API.'sync')->assertStatus(503);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_paged_import_search_history_and_private_metadata(): void
    {
        $this->runSync();
        $this->getJson(self::API.'conversations?search=Fict')->assertOk()->assertJsonPath('data.0.contact.name', 'Fictional Customer')->assertJsonPath('data.0.unread_count', 1)->assertJsonPath('data.0.last_message.preview', 'Thanks 💍')->assertJsonPath('data.0.activity_at', '2026-01-03T07:00:00.000000Z')->assertDontSee('signature');
        $this->getJson(self::API.'conversations?search=%25')->assertJsonCount(0, 'data');
        $url = self::API.'conversations/1';
        $this->getJson($url.'/contact')->assertJsonPath('data.avatar_available', true);
        $this->getJson($url.'/messages?per_page=1')->assertJsonPath('data.0.direction', 'outgoing')->assertJsonPath('meta.has_more', true);
        $this->getJson($url.'/messages?per_page=1&page=2')->assertJsonPath('data.0.direction', 'incoming')->assertJsonPath('data.0.body', 'Hello مرحبا سلام 💎')->assertDontSee('fbcdn')->assertDontSee('signed-private');
        $this->getJson($url.'/media')->assertJsonCount(2, 'data')->assertJsonPath('data.0.kind', 'video')->assertJsonPath('data.1.width', 320)->assertDontSee('private');
        $this->assertDatabaseMissing('instagram_messages', ['body' => 'Hello مرحبا سلام 💎']);
        $this->assertSame(7, $this->calls);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$this->a->access_token));
            $this->assertStringStartsWith('https://graph.facebook.com/v24.0/', $request->url());
            $this->assertStringNotContainsString('access_token', $request->url());
        }
        Http::assertSent(fn ($r) => ($r['platform'] ?? null) === 'instagram' && ($r['after'] ?? null) === 'next_1');
    }

    public function test_private_previews_require_admin_and_ownership_and_limit_upstream_size(): void
    {
        $this->runSync();
        $url = self::API.'conversations/1/';
        $this->assertDatabaseMissing('instagram_message_attachments', ['private_source' => 'https://a.fbcdn.net/private']);
        $this->getJson($url.'messages')->assertDontSee('fbcdn')->assertJsonPath('data.1.attachments.0.preview_available', true);
        $mock = $this->mock(MetaCdn::class);
        $mock->shouldReceive('open')->times(4)->andReturn(
            new Response(200, ['Content-Type' => 'image/jpeg', 'Content-Length' => '3'], 'abc'),
            new Response(200, ['Content-Type' => 'image/jpeg', 'Content-Length' => '14000000']),
            new Response(200, ['Content-Type' => 'text/html', 'Content-Length' => '3']),
            new Response(403));
        $this->get($url.'attachments/1')->assertOk()->assertStreamedContent('abc');
        $this->get($url.'avatar')->assertStatus(413);
        $this->get($url.'avatar')->assertStatus(502);
        $this->get($url.'avatar')->assertGone();
        $this->get($url.'attachments/2')->assertNotFound();
        $this->get($url.'avatar?url=test')->assertBadRequest();
        $this->actingAs(User::factory()->create(['role' => 'staff']))->getJson($url.'avatar')->assertForbidden();
        $this->a->forceFill(['facebook_page_id' => '99'])->save();
        $this->actingAs($this->admin)->getJson($url.'attachments/1')->assertNotFound();
    }

    public function test_internal_read_state_is_per_user_monotonic_and_local(): void
    {
        $this->runSync();
        $url = self::API.'conversations/1';
        $count = $this->calls;
        $this->postJson($url.'/read', ['through_id' => 999])->assertNotFound();
        $this->postJson($url.'/read', ['through_id' => 2])->assertOk();
        $this->postJson($url.'/read', ['through_id' => 1])->assertJsonPath('data.through_id', 2);
        $this->getJson($url)->assertJsonPath('data.unread_count', 0);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->getJson($url)->assertJsonPath('data.unread_count', 1);
        $this->assertSame($count, $this->calls);
    }

    public function test_incremental_individual_and_full_never_duplicate_or_delete(): void
    {
        $this->failure = 'missing';
        $this->runSync();
        $this->getJson(self::API.'conversations/1/contact')->assertJsonPath('data.username', 'fiction')->assertJsonPath('data.name', null);
        $before = $this->calls;
        $this->runSync();
        $this->assertSame(4, $this->calls - $before);
        $this->failure = '';
        $this->runSync(['conversation_id' => 1]);
        $this->runSync(['mode' => 'full']);
        $this->failure = 'empty';
        $this->runSync(['mode' => 'full']);
        $this->assertDatabaseCount('instagram_contacts', 1);
        $this->assertDatabaseCount('instagram_conversations', 1);
        $this->assertDatabaseCount('instagram_messages', 2);
        $this->assertDatabaseCount('instagram_message_attachments', 2);
    }

    public function test_profile_consent_denial_preserves_five_messages_and_allows_later_enrichment(): void
    {
        $this->fiveMessages = true;
        $this->participant['name'] = 'Participant Name';
        $denied = [['error' => ['code' => 230, 'message' => 'User consent is required to access user profile']], 403];
        $this->overrides['/v24.0/22'] = $denied;
        $this->runSync();
        $contact = InstagramContact::sole();
        $this->assertSame('22', $contact->participant_id);
        $this->assertSame('Participant Name', $contact->name);
        $this->assertSame('fiction', $contact->username);
        $this->assertNull($contact->avatar);
        $this->assertDatabaseHas('instagram_conversations', ['instagram_contact_id' => $contact->id, 'external_id' => 't_123']);
        $this->assertDatabaseCount('instagram_messages', 5);
        $this->assertDatabaseCount('instagram_message_attachments', 2);

        $this->overrides['/v24.0/22'] = [[
            'id' => '22', 'name' => 'Enriched Name', 'username' => 'enriched',
            'profile_pic' => 'https://a.fbcdn.net/example.jpg',
        ], 200];
        $this->runSync(['mode' => 'full']);
        foreach ([$denied, [['id' => '22', 'name' => '  ', 'username' => '', 'profile_pic' => null], 200]] as $response) {
            $this->overrides['/v24.0/22'] = $response;
            $this->runSync(['conversation_id' => 1]);
            $contact->refresh();
            $this->assertSame('22', $contact->participant_id);
            $this->assertSame('Enriched Name', $contact->name);
            $this->assertSame('enriched', $contact->username);
            $this->assertSame('https://a.fbcdn.net/example.jpg', $contact->avatar);
        }
        $this->assertDatabaseCount('instagram_contacts', 1);
        $this->assertDatabaseCount('instagram_conversations', 1);
        $this->assertDatabaseCount('instagram_messages', 5);
        $this->assertDatabaseCount('instagram_message_attachments', 2);
    }

    public function test_consent_denial_without_participant_names_stores_no_placeholder(): void
    {
        $this->participant = ['id' => '22'];
        $this->overrides['/v24.0/22'] = [['error' => ['code' => 230]], 403];
        $this->runSync();
        $this->assertDatabaseHas('instagram_contacts', ['participant_id' => '22', 'username' => null, 'name' => null, 'avatar' => null]);
    }

    #[TestWith(['/v24.0/me', 230, 403, 'permission_denied'])]
    #[TestWith(['/v24.0/77/conversations', 230, 403, 'permission_denied'])]
    #[TestWith(['/v24.0/t_123/messages', 230, 403, 'permission_denied'])]
    #[TestWith(['/v24.0/22', 10, 403, 'permission_denied'])]
    #[TestWith(['/v24.0/22', 190, 400, 'token_rejected'])]
    #[TestWith(['/v24.0/22', 4, 429, 'rate_limited'])]
    #[TestWith(['/v24.0/22', 999, 400, 'provider_rejected'])]
    public function test_only_profile_consent_is_optional(string $path, int $code, int $status, string $state): void
    {
        $this->overrides[$path] = [['error' => ['code' => $code]], $status];
        $this->runSync([], $state);
        $this->assertDatabaseCount('instagram_contacts', 0);
        $this->assertDatabaseCount('instagram_messages', 0);
    }

    public function test_concurrency_and_stale_jobs(): void
    {
        $job = $this->requestSync();
        Http::assertNothingSent();
        $this->postJson(self::API.'sync')->assertConflict();
        $job->handle(app(InboxSync::class));
        $before = $this->calls;
        $job->handle(app(InboxSync::class));
        $this->assertSame($before, $this->calls);
        $this->a->forceFill(['status' => 'disconnected'])->save();
        Queue::pushed(SyncInstagramInbox::class)->last()->handle(app(InboxSync::class));
        $this->assertSame($before, $this->calls);
        $this->getJson(self::API.'conversations')->assertConflict();
    }

    public function test_page_switch_blocks_access_and_stale_write(): void
    {
        $this->failure = 'switch';
        $this->requestSync()->handle(app(InboxSync::class));
        Queue::pushed(SyncInstagramInbox::class)->last()->handle(app(InboxSync::class));
        $this->assertDatabaseCount('instagram_messages', 0);
        $this->a->forceFill(['facebook_page_id' => '77'])->save();
        $this->failure = '';
        $this->runSync();
        $this->a->forceFill(['instagram_user_id' => '33'])->save();
        $this->getJson(self::API.'conversations')->assertJsonCount(0, 'data');
        foreach (['', '/messages', '/media', '/contact'] as $suffix) {
            $this->getJson(self::API.'conversations/1'.$suffix)->assertNotFound();
        }
        $this->postJson(self::API.'conversations/1/read', ['through_id' => 1])->assertNotFound();
        $this->postJson(self::API.'sync', ['conversation_id' => 1])->assertNotFound();
    }

    public function test_recent_window_stops_before_unavailable_message_details(): void
    {
        $this->failure = 'window';
        $this->runSync();
        $this->assertSame(6, $this->calls);
        $this->assertDatabaseCount('instagram_messages', 20);
        $this->getJson(self::API.'conversations/1')->assertJsonPath('data.unread_count', 20)->assertJsonPath('data.last_message.preview', 'message 20');
    }

    #[TestWith(['broken', 'failed', 6])]
    #[TestWith(['foreign', 'failed', 7])]
    #[TestWith(['expired', 'token_rejected', 1])]
    #[TestWith(['denied', 'permission_denied', 1])]
    #[TestWith(['limited', 'rate_limited', 3])]
    #[TestWith(['timeout', 'failed', 6])]
    #[TestWith(['identity', 'failed', 1])]
    #[TestWith(['host', 'failed', 2])]
    #[TestWith(['partial', 'failed', 14])]
    public function test_safe_failures(string $failure, string $status, int $calls): void
    {
        $this->failure = $failure;
        $this->runSync([], $status);
        $this->assertSame($calls, $this->calls);
        $this->assertDatabaseCount('instagram_messages', $failure === 'partial' ? 2 : 0);
        if ($failure === 'limited') {
            $this->postJson(self::API.'sync')->assertTooManyRequests();
        }
    }
}
