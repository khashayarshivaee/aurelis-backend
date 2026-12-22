<?php

namespace Tests\Feature;

use App\Events\InstagramMessageReceived;
use App\Jobs\ProcessInstagramWebhook;
use App\Jobs\RefreshInstagramAvatar;
use App\Models\InstagramAccount;
use App\Models\InstagramMessage;
use App\Models\User;
use App\Services\Instagram\InboxStore;
use App\Services\Instagram\InstagramWebhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InstagramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/instagram/webhook';

    private const TABLE = 'instagram_webhook_events';

    private const THREAD = ['id' => 'thread', 'participants' => ['data' => [['id' => '11'], ['id' => '22']]]];

    private InstagramAccount $account;

    private string $verify;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        Queue::fake();
        $this->secret = Str::random(48);
        $this->verify = Str::random(48);
        config(['queue.default' => 'redis', 'services.instagram.version' => 'v24.0', 'services.instagram.webhook.enabled' => true, 'services.instagram.webhook.secret' => $this->secret, 'services.instagram.webhook.verify_token' => $this->verify]);
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'instagram_user_id' => '11', 'username' => 'demo', 'access_token' => '', 'unified_login' => true, 'inbox_provider' => 'unified', 'inbox_access_token' => Str::random(52), 'connection_snapshot' => ['permissions' => ['instagram_manage_messages'], 'features' => ['inbox' => 'available']], 'status' => 'connected'])->save();
        $this->account->refresh();
    }

    private function notification(string $mid = 'mid.1', array $message = [], bool $out = false, int $ago = 10): array
    {
        return ['sender' => ['id' => $out ? '11' : '22'], 'recipient' => ['id' => $out ? '22' : '11'], 'timestamp' => now()->subSeconds($ago)->timestamp * 1000, 'message' => ['mid' => $mid] + ($message ?: ['text' => 'سلام 💎'])];
    }

    private function raw(string $raw, ?string $signature = null): TestResponse
    {
        $signature ??= 'sha256='.hash_hmac('sha256', $raw, $this->secret);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== '') {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = $signature;
        }

        return $this->call('POST', self::URL, [], [], [], $headers, $raw);
    }

    private function deliver(array $items, array $extra = []): TestResponse
    {
        return $this->raw(json_encode(['object' => 'instagram', 'entry' => [['id' => '11', 'messaging' => $items], ...$extra]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    private function work(): void
    {
        foreach (DB::table(self::TABLE)->where('status', 'queued')->orderBy('id')->pluck('id') as $id) {
            (new ProcessInstagramWebhook($id))->handle(app(InstagramWebhooks::class));
        }
    }

    private function seedThread(array $messages = []): void
    {
        app(InboxStore::class)->save($this->account, self::THREAD + ['updated_time' => now()->subHour()->timestamp], ['name' => 'Example'], $messages);
    }

    public function test_avatar_is_private_and_bursts_use_one_profile_lookup(): void
    {
        $this->seedThread();
        $this->deliver([$this->notification('avatar.1'), $this->notification('avatar.2')])->assertOk();
        $this->work();
        Queue::assertPushed(RefreshInstagramAvatar::class, 1);
        Http::assertNothingSent();

        $url = 'https://example.cdninstagram.com/photo';
        Http::fake(['*/22*' => Http::response(['id' => '22', 'profile_pic' => $url])]);
        $job = Queue::pushed(RefreshInstagramAvatar::class)->first();
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
        $contact = $this->account->conversations()->sole()->contact;
        $this->assertSame($url, $contact->avatar);
        $this->assertNotSame($url, $contact->getRawOriginal('avatar'));
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    #[TestWith([403, ['error' => ['code' => 230]]])]
    #[TestWith([200, ['id' => '22', 'profile_pic' => 'https://invalid.example/photo']])]
    public function test_denied_or_invalid_avatar_preserves_prior_photo(int $status, array $response): void
    {
        $this->seedThread();
        $thread = $this->account->conversations()->sole();
        $url = 'https://example.cdninstagram.com/old';
        $thread->contact->forceFill(['avatar' => $url])->saveOrFail();
        Http::fake(['*/22*' => Http::response($response, $status)]);
        $job = new RefreshInstagramAvatar($this->account->id, $thread->id, $this->account->inboxGeneration());
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
        $this->assertSame($url, $thread->contact->fresh()->avatar);
    }

    public function test_obsolete_avatar_job_skips_network(): void
    {
        $this->seedThread();
        $job = new RefreshInstagramAvatar($this->account->id, $this->account->conversations()->sole()->id, 'obsolete');
        app()->call([$job, 'handle']);
        Http::assertNothingSent();
    }

    public function test_exact_handshake_and_private_routes(): void
    {
        $url = self::URL.'?hub.mode=subscribe&hub.challenge=000173&hub.verify_token=';
        $this->get($url.$this->verify)->assertOk()->assertContent('000173')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->get(str_replace('hub.', 'hub_', $url).$this->verify)->assertOk();
        $this->get($url.$this->verify.'%20')->assertForbidden();
        $this->get(str_replace('000173', '%20x%20', $url).$this->verify)->assertContent(' x ');
        $this->get($url.'bad')->assertForbidden()->assertDontSee($this->verify);
        $this->get(str_replace('subscribe', 'other', $url).$this->verify)->assertForbidden();
        $this->get(self::URL)->assertForbidden();
        $this->getJson('/api/v1/instagram/inbox/conversations')->assertUnauthorized();
    }

    #[TestWith(['enabled', false])]
    #[TestWith(['secret', null])]
    #[TestWith(['verify_token', ''])]
    public function test_disabled_or_unconfigured(string $field, mixed $value): void
    {
        config(['services.instagram.webhook.'.$field => $value]);
        $this->get(self::URL.'?hub.mode=subscribe&hub.challenge=17&hub.verify_token='.$this->verify)->assertForbidden();
        $this->deliver([$this->notification()])->assertForbidden();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_signature_is_checked_on_exact_bytes_before_decoding(): void
    {
        $raw = '{"object":"instagram","entry":[]}';
        foreach (['', 'invalid', 'sha256='.str_repeat('f', 64)] as $signature) {
            $this->raw('malformed', $signature)->assertForbidden();
        }
        $this->raw($raw.' ', 'sha256='.hash_hmac('sha256', $raw, $this->secret))->assertForbidden();
        $this->raw('{')->assertBadRequest();
        $this->raw($raw)->assertBadRequest();
        $this->raw(str_repeat('x', 1048577))->assertStatus(413);
        $this->deliver([$this->notification()], [['id' => '11', 'messaging' => 'invalid']])->assertBadRequest();
        $this->assertDatabaseCount(self::TABLE, 0);
        Queue::assertNothingPushed();
    }

    public function test_durable_acceptance_failure_is_not_acknowledged(): void
    {
        Schema::drop(self::TABLE);
        $this->deliver([$this->notification()])->assertStatus(503)->assertContent('');
        Queue::assertNothingPushed();
    }

    public function test_replay_batch_concurrent_claim_and_targeted_resolution(): void
    {
        Event::fake([InstagramMessageReceived::class]);
        $first = $this->notification();
        $second = $this->notification('mid.2', ['text' => 'Older'], ago: 100);
        for ($i = 0; $i < 2; $i++) {
            $this->deliver([$first, $second, $first], [['id' => '11', 'messaging' => [$this->notification('mid.3', ['is_unsupported' => true], ago: 120)]]])->assertOk();
        }
        $this->assertDatabaseCount(self::TABLE, 3);
        Queue::assertPushed(ProcessInstagramWebhook::class, 3);
        Queue::assertPushedOn('instagram-webhooks', ProcessInstagramWebhook::class);
        $this->assertStringNotContainsString('Older', DB::table(self::TABLE)->get()[1]->payload);
        Http::assertNothingSent();
        Http::fake(function () use ($first) {
            $this->deliver([$first])->assertOk();
            app(InstagramWebhooks::class)->process(DB::table(self::TABLE)->first()->id);

            return Http::response(['data' => [self::THREAD]]);
        });
        $this->work();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://graph.facebook.com/v24.0/11/conversations?') && $r['user_id'] === '22' && $r->hasHeader('Authorization', 'Bearer '.$this->account->inbox_access_token));
        $this->assertDatabaseCount('instagram_contacts', 1);
        $this->assertDatabaseCount('instagram_messages', 3);
        $this->assertSame(3, DB::table(self::TABLE)->where('status', 'processed')->whereNull('payload')->count());
        $thread = $this->account->conversations()->sole();
        $this->assertSame('سلام 💎', $thread->latestMessage->body);
        $this->assertNull($thread->contact->name);
        $this->assertSame(0, $thread->provider_activity_at->timestamp);
        $this->assertSame(now()->subSeconds(10)->timestamp, $thread->activity_at->timestamp);
        $this->assertDatabaseHas('instagram_messages', ['content_kind' => 'unsupported']);
        Event::assertDispatchedTimes(InstagramMessageReceived::class, 3);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->getJson('/api/v1/instagram/inbox/conversations')->assertJsonPath('data.0.unread_count', 3);
    }

    public function test_attachment_privacy_sync_after_hook_and_existing_profile(): void
    {
        $this->seedThread();
        $cdn = 'https://example.cdninstagram.com/asset';
        $files = [['type' => 'image', 'payload' => ['url' => $cdn]], ['type' => 'video', 'payload' => ['url' => 'http://127.0.0.1/']], ['type' => 'audio']];
        $this->deliver([$this->notification('mid.1', ['attachments' => $files]), $this->notification('story', ['reply_to' => ['story' => ['id' => '7']]]), $this->notification('share', ['attachments' => [['type' => 'ig_reel']]])])->assertOk();
        $this->work();
        $thread = $this->account->conversations()->sole();
        $this->assertSame('Example', $thread->contact->name);
        $this->assertSame(now()->subHour()->timestamp, $thread->provider_activity_at->timestamp);
        $this->assertDatabaseHas('instagram_messages', ['content_kind' => 'story']);
        $this->assertDatabaseHas('instagram_messages', ['content_kind' => 'share']);
        $assets = InstagramMessage::where('external_id', 'mid.1')->sole()->attachments()->orderBy('id')->get();
        $this->assertSame($cdn, $assets[0]->private_source);
        $this->assertNull($assets[1]->private_source);
        $this->assertSame('file', $assets[2]->kind);
        $this->assertDatabaseMissing('instagram_message_attachments', ['private_source' => $cdn]);
        $this->seedThread([['id' => 'mid.1', 'created_time' => now()->subSeconds(10)->timestamp, 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'attachments' => ['data' => [['id' => 'a', 'image_data' => ['width' => 10]], ['id' => 'b', 'video_data' => ['width' => 20]], ['id' => 'c']]]]]);
        $this->assertDatabaseCount('instagram_messages', 3);
        $this->assertDatabaseCount('instagram_message_attachments', 3);
        $this->assertSame($cdn, $assets[0]->fresh()->private_source);
        $this->assertSame(10, $assets[0]->fresh()->width);
        Http::assertNothingSent();
    }

    public function test_sync_first_and_echo_reconcile_without_reopening_reads(): void
    {
        $this->seedThread([['id' => 'mid.1', 'created_time' => now()->subSeconds(15)->timestamp, 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'message' => 'Synced']]);
        $thread = $this->account->conversations()->sole();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson('/api/v1/instagram/inbox/conversations/'.$thread->id.'/read', ['through_id' => $thread->latestMessage->id])->assertOk();
        DB::table('instagram_replies')->insert(['client_id' => (string) Str::uuid(), 'instagram_conversation_id' => $thread->id, 'generation' => $this->account->inboxGeneration(), 'attempt' => 1, 'payload_hash' => hash('sha256', 'payload'), 'provider_hash' => hash('sha256', 'echo'), 'status' => 'unknown']);
        $this->deliver([$this->notification(), $this->notification('echo', ['text' => 'Reply', 'is_echo' => true], true), $this->notification('native', ['text' => 'Native'], true)])->assertOk();
        $this->work();
        $this->assertDatabaseCount('instagram_messages', 3);
        $this->assertSame('Synced', InstagramMessage::where('external_id', 'mid.1')->sole()->body);
        $this->assertDatabaseHas('instagram_replies', ['status' => 'sent', 'instagram_message_id' => InstagramMessage::where('external_id', 'echo')->sole()->id]);
        $this->getJson('/api/v1/instagram/inbox/conversations')->assertJsonPath('data.0.unread_count', 0);
        Http::assertNothingSent();
    }

    public function test_other_accounts_self_messages_and_spoofed_echoes_are_ignored(): void
    {
        $this->deliver([['recipient' => ['id' => '33']] + $this->notification(), ['sender' => ['id' => '11']] + $this->notification(), $this->notification('echo', ['is_echo' => true])], [['id' => '44', 'messaging' => [$this->notification()]]])->assertOk();
        $this->assertDatabaseCount(self::TABLE, 0);
        Queue::assertNothingPushed();
    }

    public function test_reactions_changes_seen_and_postback_are_metadata_only(): void
    {
        $reaction = ['timestamp' => now()->timestamp, 'reaction' => ['mid' => 'm', 'action' => 'react']];
        $this->deliver([$reaction, array_reverse($reaction), ['reaction' => ['mid' => 'm', 'action' => 'unreact']] + $reaction, ['read' => ['mid' => 'm']], ['postback' => ['payload' => 'private']]], [['id' => '11', 'changes' => [['field' => 'comments', 'value' => ['id' => '1']], ['field' => 'mentions'], ['field' => 'future']]]])->assertOk();
        $this->assertSame(7, DB::table(self::TABLE)->where('status', 'ignored')->whereNull('payload')->count());
        $this->assertDatabaseCount('instagram_messages', 0);
        Queue::assertNothingPushed();
    }

    public function test_stale_worker_and_dispatch_outage_recover_then_purge(): void
    {
        Queue::swap(new class
        {
            public function pushOn(): void
            {
                throw new \RuntimeException('private');
            }
        });
        $this->deliver([$this->notification()])->assertOk()->assertDontSee('private');
        $this->assertDatabaseHas(self::TABLE, ['status' => 'pending', 'error' => 'dispatch']);
        Queue::fake();
        $this->travel(2)->minutes();
        $events = app(InstagramWebhooks::class);
        $events->recover();
        Queue::assertPushed(ProcessInstagramWebhook::class);
        DB::table(self::TABLE)->update(['status' => 'processing', 'attempts' => 1, 'available_at' => now()->subMinute()]);
        $events->recover();
        $this->seedThread();
        $this->work();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'processed', 'attempts' => 2, 'payload' => null]);
        $this->travel(31)->days();
        $events->cleanup();
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->assertDatabaseCount('instagram_messages', 1);
    }

    public function test_rate_limit_partial_processing_and_retry(): void
    {
        $this->seedThread();
        $this->deliver([['sender' => ['id' => '33']] + $this->notification('new'), $this->notification()])->assertOk();
        Http::fakeSequence()->push(['error' => ['code' => 4]], 429, ['Retry-After' => '180'])->push(['data' => [['id' => 'other', 'participants' => ['data' => [['id' => '11'], ['id' => '33']]]]]]);
        $this->work();
        $this->assertDatabaseCount('instagram_messages', 1);
        $this->assertDatabaseHas(self::TABLE, ['error' => 'rate_limited', 'status' => 'pending']);
        $this->travel(2)->minutes();
        app(InstagramWebhooks::class)->recover();
        $this->work();
        Http::assertSentCount(1);
        $this->travel(2)->minutes();
        app(InstagramWebhooks::class)->recover();
        $this->work();
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    #[TestWith(['disconnect'])]
    #[TestWith(['rotation'])]
    public function test_connection_fence(string $case): void
    {
        $this->deliver([$this->notification()])->assertOk();
        if ($case === 'rotation') {
            $this->account->setInboxCredential(Str::random(48));
        } else {
            $this->account->status = 'disconnected';
        }
        $this->account->save();
        $this->work();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'failed', 'error' => 'account_mismatch', 'payload' => null]);
        Http::assertNothingSent();
    }

    public function test_diagnostics_and_explicit_subscription_preserve_existing_fields(): void
    {
        $this->artisan('instagram:webhook-status')->expectsOutput('Enabled: yes')->expectsOutput('Connected: yes')->expectsOutput('pending: 0')->assertSuccessful();
        $this->artisan('instagram:webhook-subscribe')->assertFailed();
        Http::assertNothingSent();
        $remote = ['data' => [['id' => '77', 'subscribed_fields' => ['mentions']]]];
        Http::fakeSequence()->push($remote)->push($remote)->push(['success' => true]);
        $this->artisan('instagram:webhook-status --remote --app-id=77')->expectsOutput('Subscription: mentions')->assertSuccessful();
        $this->artisan('instagram:webhook-subscribe --apply --app-id=77')->assertSuccessful();
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v24.0/11/subscribed_apps' && $r->method() === 'POST' && $r['subscribed_fields'] === 'mentions,messages,message_reactions,messaging_seen,messaging_postbacks' && $r->hasHeader('Authorization', 'Bearer '.$this->account->inbox_access_token));
    }

    public function test_empty_subscription_and_incomplete_list_safety(): void
    {
        Http::fakeSequence()->push(['data' => []])->push(['success' => true])->push(['data' => [['id' => '77']]])->push(['data' => [], 'paging' => ['next' => 'private']])->push(['data' => [['id' => '88', 'subscribed_fields' => ['mentions']]]]);
        $this->artisan('instagram:webhook-subscribe --apply --app-id=77')->assertSuccessful();
        for ($i = 0; $i < 3; $i++) {
            $this->artisan('instagram:webhook-subscribe --apply --app-id=77')->assertFailed();
        }
        Http::assertSentCount(5);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'POST'));
    }

    public function test_unknown_participant_retries_are_bounded(): void
    {
        Http::fake(fn () => Http::response(['data' => []]));
        $this->deliver([$this->notification()])->assertOk();
        for ($i = 0; $i < 10; $i++) {
            $this->work();
            if ($i === 5) {
                $this->assertNotNull(DB::table(self::TABLE)->value('payload'));
            }
            $this->travel(125)->minutes();
            app(InstagramWebhooks::class)->recover();
        }
        Http::assertSentCount(20);
        $this->assertDatabaseHas(self::TABLE, ['attempts' => 10, 'status' => 'failed', 'payload' => null, 'error' => 'exhausted:no_match']);
        $this->assertDatabaseCount('instagram_contacts', 0);
    }

    public function test_token_rotation_during_targeted_lookup_cancels_the_write(): void
    {
        Http::fake(function () {
            $this->account->setInboxCredential(Str::random(50));
            $this->account->save();

            return Http::response(['data' => [self::THREAD]]);
        });
        $this->deliver([$this->notification()]);
        $this->work();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'failed', 'error' => 'account_mismatch']);
        $this->assertDatabaseCount('instagram_messages', 0);
    }

    public function test_other_participant_lookup_cannot_create_a_thread(): void
    {
        Http::fake(fn () => Http::response(['data' => [self::THREAD]]));
        $this->deliver([['sender' => ['id' => '33']] + $this->notification()]);
        $this->work();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'pending', 'error' => 'no_match']);
        $this->assertDatabaseCount('instagram_contacts', 0);
    }

    public function test_no_inline_processing_and_expired_backlog_is_purged(): void
    {
        config(['queue.default' => 'sync']);
        $this->deliver([$this->notification()])->assertOk();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'pending']);
        $this->travel(25)->hours();
        app(InstagramWebhooks::class)->recover();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'failed', 'error' => 'expired', 'payload' => null]);
    }

    public function test_sync_wins_race_during_lookup(): void
    {
        Http::fake(function () {
            $this->seedThread([['id' => 'mid.1', 'created_time' => now()->subSeconds(15)->timestamp, 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'message' => 'Synced']]);

            return Http::response(['data' => [self::THREAD]]);
        });
        $this->deliver([$this->notification()]);
        $this->work();
        $this->assertDatabaseCount('instagram_messages', 1);
        $this->assertDatabaseCount('instagram_conversations', 1);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'processed']);
    }

    public function test_ignored_filter_and_later_verified_match(): void
    {
        $unrelated = ['data' => array_map(fn ($peer) => ['id' => 'other'.$peer, 'participants' => ['data' => [['id' => '11'], ['id' => $peer]]]], ['33', '44']),
            'paging' => ['next' => 'https://graph.facebook.com/next', 'cursors' => ['after' => 'page2']]];
        Http::fakeSequence()->push($unrelated)->push($unrelated)->push(['data' => [self::THREAD]]);
        $this->deliver([$this->notification()]);
        $this->work();
        Http::assertSent(fn ($r) => ($r['after'] ?? null) === 'page2' && ! isset($r['user_id']));
        $this->assertSame('22', $this->account->conversations()->sole()->contact->participant_id);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'processed', 'payload' => null]);
    }

    public function test_valid_match_with_next_and_ambiguous_results(): void
    {
        $page = ['data' => [self::THREAD], 'paging' => ['next' => 'https://graph.facebook.com/next', 'cursors' => ['after' => 'page2']]];
        Http::fakeSequence()->push($page)->push(['data' => [self::THREAD, ['id' => 'another'] + self::THREAD]])->push($page)->push(['data' => [self::THREAD]]);
        $this->deliver([$this->notification()]);
        $this->work();
        $this->assertDatabaseHas(self::TABLE, ['error' => 'ambiguous', 'status' => 'pending']);
        $this->assertDatabaseCount('instagram_messages', 0);
        $this->travel(2)->minutes();
        app(InstagramWebhooks::class)->recover();
        $this->work();
        $this->assertDatabaseCount('instagram_messages', 1);
    }

    public function test_subscription_without_app_identity_is_read_only(): void
    {
        Http::fake(fn () => Http::response(['data' => [['subscribed_fields' => ['messages']]]]));
        $this->artisan('instagram:webhook-status --remote --app-id=77')->expectsOutput('Fields observed, application identity unverified')->assertSuccessful();
        $this->artisan('instagram:webhook-subscribe --apply --app-id=77')->assertFailed();
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_native_echo_and_late_messages_classify_by_provider_time(): void
    {
        $this->seedThread();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $url = '/api/v1/instagram/inbox/conversations';
        $this->deliver([$this->notification('first', ago: 60), $this->notification('echo', ['is_echo' => true, 'text' => 'ok'], true, 30), $this->notification('old', ago: 50)]);
        $this->work();
        $this->getJson($url)->assertJsonPath('counts.new_requests', 0)->assertJsonPath('counts.unanswered', 0);
        $this->deliver([$this->notification('fresh'), $this->notification('late', out: true, ago: 40), $this->notification('unknown', ['is_unsupported' => true], ago: 1)]);
        $this->work();
        $this->getJson($url)->assertJsonPath('counts.new_requests', 0)->assertJsonPath('counts.unanswered', 1);
    }
}
