<?php

namespace Tests\Feature;

use App\Events\InstagramMessageReceived;
use App\Jobs\BroadcastInstagramInbox;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\User;
use App\Services\Instagram\InboxRealtime;
use App\Services\Instagram\InboxStore;
use App\Services\Instagram\WebhookMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstagramRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private InstagramAccount $account;

    private InstagramConversation $thread;

    private array $input;

    private array $row;

    private string $path;

    private const ACCEPTED = ['recipient_id' => '22', 'message_id' => 'mid.1'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeSecond();
        config(['services.instagram.version' => 'v24.0', 'app.url' => 'https://localhost']);
        URL::forceScheme('https');
        config(['sanctum.stateful' => ['localhost']]);
        Queue::fake();
        config(['broadcasting.connections.reverb.app_id' => 'local', 'broadcasting.connections.reverb.secret' => Str::random(32), 'broadcasting.connections.reverb.key' => Str::random(24)]);
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'instagram_user_id' => '11', 'username' => 'demo', 'access_token' => '', 'unified_login' => true, 'inbox_provider' => 'unified', 'inbox_access_token' => Str::random(52), 'connection_snapshot' => ['permissions' => ['instagram_manage_messages'], 'features' => ['inbox' => 'available', 'analytics' => 'missing_permission']], 'status' => 'connected'])->save();
        $this->account->refresh();
        $this->row = ['id' => 'thread', 'updated_time' => now()->subHour()->timestamp, 'participants' => ['data' => [['id' => '11'], ['id' => '22']]]];
        app(InboxStore::class)->save($this->account, $this->row, [], [['id' => 'in', 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'message' => 'Hi', 'created_time' => $this->row['updated_time']]]);
        config(['services.instagram.realtime.enabled' => true]);
        $this->thread = $this->account->conversations()->firstOrFail();
        $this->path = '/api/v1/instagram/inbox/conversations/'.$this->thread->id.'/messages';
        $this->input = ['text' => "سلام 💎\nHello", 'client_id' => (string) Str::uuid(), 'generation' => $this->account->inboxGeneration()];
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    private const AUTH = '/api/v1/instagram/inbox/broadcasting/auth';

    private function params(): array
    {
        return ['channel_name' => 'private-'.InboxRealtime::settings($this->account)['channel'], 'socket_id' => '101.202'];
    }

    public function test_only_active_admin_and_current_private_epoch(): void
    {
        $params = $this->params();
        $this->postJson(self::AUTH, $params)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'staff']))->postJson(self::AUTH, $params)->assertForbidden();
        $this->admin();
        $this->getJson('/api/v1/instagram/inbox/conversations')->assertOk()->assertJsonPath('realtime.key', config('broadcasting.connections.reverb.key'))->assertDontSee(config('broadcasting.connections.reverb.secret'));
        $this->postJson(self::AUTH, $params)->assertOk()->assertJsonStructure(['auth']);
        $this->postJson(self::AUTH, ['channel_name' => 'private-instagram.inbox.99'] + $params)->assertForbidden();
        $this->postJson(self::AUTH, ['channel_name' => substr($params['channel_name'], 8)] + $params)->assertForbidden();
        $this->account->setInboxCredential(Str::random(48));
        $this->account->save();
        $this->postJson(self::AUTH, $params)->assertForbidden();
    }

    public function test_inactive_admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => false]))->withHeader('Origin', 'http://localhost')->postJson(self::AUTH, $this->params())->assertForbidden();
    }

    public function test_notifications_only_after_commit_with_minimal_metadata(): void
    {
        $event = new InstagramMessageReceived($this->account->id, $this->thread->id, 5, 'incoming');
        DB::beginTransaction();
        event($event);
        DB::rollBack();
        Queue::assertNothingPushed();
        DB::transaction(function () use ($event) {
            event($event);
            Queue::assertNothingPushed();
        });
        Queue::assertPushedOn('instagram-broadcasts', BroadcastInstagramInbox::class);
        $job = Queue::pushed(BroadcastInstagramInbox::class)->sole();
        $this->assertSame(['event_id', 'type', 'account_id', 'conversation_id', 'message_id', 'direction', 'timestamp'], array_keys($job->data));
        $this->assertSame('incoming', $job->data['direction']);
        $this->assertSame(5, $job->data['message_id']);
        $this->assertStringNotContainsString($this->account->inbox_access_token, serialize($job));
        Broadcast::shouldReceive('connection')->with('reverb')->once()->andThrow(new \RuntimeException('private'));
        $this->expectExceptionMessage('Inbox broadcast transport unavailable.');
        $job->handle();
    }

    public function test_webhook_and_echo_only_notify_once_per_message(): void
    {
        foreach ([true, false] as $out) {
            for ($i = 0; $i < 2; $i++) {
                DB::transaction(fn () => app(WebhookMessage::class)->save($this->account, $this->row, ['peer' => '22', 'out' => $out, 'message' => ['mid' => $out ? 'echo' : 'new', 'text' => 'sensitive']], CarbonImmutable::now()));
            }
        }
        Queue::assertPushed(BroadcastInstagramInbox::class, 2);
        $this->assertSame(['outgoing', 'incoming'], Queue::pushed(BroadcastInstagramInbox::class)->pluck('data.direction')->all());
        $this->assertDatabaseCount('instagram_messages', 3);
    }

    public function test_reply_and_read_notifications_are_idempotent(): void
    {
        $this->admin();
        Http::fake(fn () => Http::response(self::ACCEPTED));
        $id = $this->thread->latestMessage->id;
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'sent');
            $this->postJson(str_replace('messages', 'read', $this->path), ['through_id' => $id])->assertOk();
        }
        Http::assertSentCount(1);
        $this->assertSame(['message', 'read'], Queue::pushed(BroadcastInstagramInbox::class)->pluck('data.type')->all());
    }

    public function test_disabled_remains_usable(): void
    {
        $params = $this->params();
        config(['services.instagram.realtime.enabled' => false]);
        $this->admin();
        $this->postJson(self::AUTH, $params)->assertForbidden();
        $this->getJson('/api/v1/instagram/inbox/conversations')->assertOk()->assertJsonPath('realtime', null);
        event(new InstagramMessageReceived($this->account->id, $this->thread->id, 1, 'incoming'));
        Queue::assertNothingPushed();
    }

    public function test_dispatch_failure_does_not_fail_accepted_reply(): void
    {
        Queue::swap(new class
        {
            public function connection(): void
            {
                throw new \RuntimeException('Unavailable');
            }
        });
        $this->admin();
        Http::fake(fn () => Http::response(self::ACCEPTED));
        $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'sent');
        $this->assertDatabaseCount('instagram_messages', 2);
        Http::assertSentCount(1);
    }

    public function test_catch_up_uses_local_message_order_and_stale_jobs_are_discarded(): void
    {
        $this->admin();
        $cursor = $this->thread->latestMessage->id;
        DB::transaction(fn () => app(WebhookMessage::class)->save($this->account, $this->row, ['peer' => '22', 'out' => false, 'message' => ['mid' => 'late', 'text' => 'Delayed']], CarbonImmutable::now()->subDay()));
        $this->getJson($this->path.'?after_id='.$cursor)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', 'Delayed');
        $this->getJson($this->path.'?after_id=-1')->assertUnprocessable();
        $job = Queue::pushed(BroadcastInstagramInbox::class)->sole();
        $this->account->setInboxCredential(Str::random(48));
        $this->account->save();
        Broadcast::shouldReceive('connection')->never();
        $job->handle();
    }

    public function test_webhook_still_commits_if_broadcast_redis_is_unavailable(): void
    {
        Queue::swap(new class
        {
            public function connection(): void
            {
                throw new \RuntimeException('Unavailable');
            }
        });
        DB::transaction(fn () => app(WebhookMessage::class)->save($this->account, $this->row, ['peer' => '22', 'out' => false, 'message' => ['mid' => 'offline', 'text' => 'Stored']], CarbonImmutable::now()));
        $this->assertDatabaseHas('instagram_messages', ['external_id' => 'offline']);
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    public function test_accept_is_idempotent_and_only_invalidates_after_commit(): void
    {
        $this->admin();
        DB::transaction(function () {
            for ($i = 0; $i < 2; $i++) {
                $this->postJson(str_replace('messages', 'accept', $this->path))->assertOk();
            }
            Queue::assertNothingPushed();
        });
        $this->assertSame(['summary'], Queue::pushed(BroadcastInstagramInbox::class)->pluck('data.type')->all());
        Http::assertNothingSent();
    }

    public function test_recovery_coalesces_multiple_threads_into_one_summary(): void
    {
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->row, ['id' => 'second', 'updated_time' => now()->timestamp, 'participants' => ['data' => [['id' => '11'], ['id' => '33']]]]]])
            ->push(['data' => [['id' => 'missing', 'created_time' => now()->subDay()->timestamp, 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'message' => 'private']]])->push(['data' => []]);
        $this->artisan('instagram:inbox-reconcile --apply')->assertSuccessful();
        $job = Queue::pushed(BroadcastInstagramInbox::class)->sole();
        $this->assertSame('recovery', $job->data['type']);
        $this->assertArrayNotHasKey('message_id', $job->data);
        $this->assertArrayNotHasKey('direction', $job->data);
    }
}
