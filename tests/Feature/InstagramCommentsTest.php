<?php

namespace Tests\Feature;

use App\Jobs\BroadcastInstagramInbox;
use App\Jobs\ProcessInstagramWebhook;
use App\Jobs\SyncInstagramComments;
use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use App\Models\InstagramMedia;
use App\Models\User;
use App\Services\Instagram\CommentImport;
use App\Services\Instagram\CommentRealtime;
use App\Services\Instagram\InstagramWebhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InstagramCommentsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/comments';

    private InstagramAccount $a;

    private InstagramMedia $media;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        Queue::fake();
        $this->secret = Str::random(50);
        config(['queue.default' => 'redis', 'services.instagram.version' => 'v24.0', 'services.instagram.webhook.enabled' => true,
            'services.instagram.webhook.secret' => $this->secret, 'services.instagram.webhook.verify_token' => Str::random(42),
            'broadcasting.connections.reverb.app_id' => 'local', 'broadcasting.connections.reverb.secret' => Str::random(50),
            'broadcasting.connections.reverb.key' => Str::random(20), 'services.instagram.realtime.enabled' => true]);
        $this->a = new InstagramAccount;
        $this->a->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'instagram_user_id' => '11', 'username' => 'house', 'access_token' => '', 'unified_login' => true,
            'inbox_provider' => 'unified', 'inbox_access_token' => Str::random(50), 'connection_snapshot' => ['features' => ['comments' => 'available', 'inbox' => 'available']], 'status' => 'connected'])->save();
        $this->a->refresh();
        $this->media = new InstagramMedia;
        $this->media->forceFill(['instagram_account_id' => $this->a->id, 'provider' => 'facebook', 'instagram_user_id' => '11', 'media_id' => '55', 'kind' => 'image', 'synced_at' => now(), 'media_url' => 'https://example.cdninstagram.com/private?sig=secret'])->save();
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    private function seedRoot(): InstagramComment
    {
        $c = new InstagramComment;
        $c->forceFill(['comment_id' => '88', 'instagram_media_id' => $this->media->id, 'body' => 'Jewellery 💎', 'username' => 'house', 'hidden' => false, 'synced_at' => now(), 'published_at' => now()])->save();

        return $c;
    }

    private function input(): array
    {
        return ['client_id' => (string) Str::uuid(), 'generation' => CommentRealtime::epoch($this->a)];
    }

    public function test_private_database_search_read_and_roles(): void
    {
        $root = $this->seedRoot();
        $path = self::API.'/'.$root->id;
        $this->getJson(self::API)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'staff']));
        $this->postJson(self::API.'/search', ['search' => 'JEWEL', 'filter' => 'unanswered'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('counts.unread', 1)
            ->assertJsonPath('data.0.actions', [])->assertDontSee('cdninstagram')->assertDontSee($this->a->inbox_access_token);
        foreach (['/sync', '/'.$root->id.'/read', '/'.$root->id.'/reply', '/'.$root->id.'/delete'] as $action) {
            $this->postJson(self::API.$action)->assertForbidden();
        }
        $this->admin();
        $this->postJson($path.'/read')->assertOk();
        $this->getJson(self::API.'?filter=unread')->assertJsonCount(0, 'data')->assertJsonPath('counts.unanswered', 1);
        $this->assertDatabaseMissing('instagram_comments', ['body' => 'Jewellery 💎']);
        Http::assertNothingSent();
    }

    public function test_reply_idempotency_business_identity_and_counters(): void
    {
        $this->admin();
        $path = self::API.'/'.$this->seedRoot()->id;
        $input = $this->input() + ['message' => 'Welcome 💎'];
        Http::fakeSequence()->push(['id' => '999999999999999999999']);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($path.'/reply', $input)->assertJsonPath('data.status', 'successful');
        }
        $this->postJson($path.'/reply', $this->input() + ['message' => 'Welcome 💎'])->assertConflict();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v24.0/88/replies' && $r['message'] === 'Welcome 💎');
        $this->getJson($path)->assertJsonPath('replies.0.business', true)->assertJsonPath('data.replies_count', 1);
        $this->getJson(self::API)->assertJsonPath('counts.unanswered', 0)->assertJsonPath('counts.replied', 1);
        $this->assertDatabaseCount('instagram_comment_actions', 1);
    }

    public function test_hide_restore_delete_and_preserve_local_tombstone(): void
    {
        $this->admin();
        $path = self::API.'/'.$this->seedRoot()->id;
        Http::fake(fn () => Http::response(['success' => true]));
        $this->postJson($path.'/hide', $this->input())->assertJsonPath('data.status', 'successful');
        $this->getJson(self::API.'?filter=hidden')->assertJsonPath('counts.hidden', 1);
        $this->postJson($path.'/unhide', $this->input())->assertJsonPath('data.status', 'successful');
        $this->postJson($path.'/delete', $this->input())->assertUnprocessable();
        $this->postJson($path.'/delete', $this->input() + ['confirmed' => true])->assertJsonPath('data.status', 'successful');
        $this->getJson($path)->assertNotFound();
        $this->assertDatabaseCount('instagram_comments', 1);
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE');
    }

    public function test_failed_and_uncertain_sends_are_never_replayed(): void
    {
        $this->admin();
        $path = self::API.'/'.$this->seedRoot()->id.'/reply';
        Http::fakeSequence()->push(['error' => ['code' => 100, 'message' => 'sensitive']], 400)->pushStatus(504);
        $this->postJson($path, $this->input() + ['message' => 'first'])->assertJsonPath('data.status', 'failed')->assertDontSee('sensitive');
        $input = $this->input() + ['message' => 'second'];
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($path, $input)->assertJsonPath('data.status', 'unknown');
        }
        $this->postJson($path, $this->input() + ['message' => 'second'])->assertConflict();
        $this->assertDatabaseCount('instagram_comments', 1);
        Http::assertSentCount(2);
    }

    public function test_generation_and_media_fences(): void
    {
        $this->admin();
        $path = self::API.'/'.$this->seedRoot()->id;
        $old = $this->input();
        $this->a->setInboxCredential(Str::random(48));
        $this->a->save();
        $this->postJson($path.'/hide', $old)->assertConflict();
        $this->media->instagram_user_id = '77';
        $this->media->save();
        $this->getJson($path)->assertNotFound();
        $this->postJson($path.'/hide', $this->input())->assertNotFound();
        $this->getJson(self::API)->assertJsonPath('counts.all', 0);
        Http::assertNothingSent();
    }

    public function test_signed_comment_delivery_and_duplicate_do_not_affect_messaging(): void
    {
        $entry = ['id' => '11', 'time' => now()->timestamp, 'changes' => [['field' => 'comments', 'value' => ['id' => '88', 'text' => 'sensitive', 'media' => ['id' => '55'], 'from' => ['id' => '22', 'username' => 'example']]]]];
        $body = json_encode(['object' => 'instagram', 'entry' => [$entry]], JSON_THROW_ON_ERROR);
        $deliver = fn ($secret) => $this->call('POST', '/api/v1/instagram/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
        $deliver('wrong')->assertForbidden();
        $deliver($this->secret)->assertOk();
        $deliver($this->secret)->assertOk();
        Queue::assertPushedOn('instagram-comments', ProcessInstagramWebhook::class);
        $this->assertStringNotContainsString('sensitive', DB::table('instagram_webhook_events')->value('payload'));
        $job = Queue::pushed(ProcessInstagramWebhook::class)->sole();
        $job->handle(app(InstagramWebhooks::class));
        $deliver($this->secret)->assertOk();
        app(InstagramWebhooks::class)->recover();
        $this->assertDatabaseHas('instagram_webhook_events', ['type' => 'comments', 'status' => 'processed', 'payload' => null]);
        $this->assertDatabaseCount('instagram_comments', 1);
        Queue::assertPushed(BroadcastInstagramInbox::class, 1);
        Http::assertNothingSent();
    }

    public function test_private_authorization_and_commit_only_metadata(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'staff']));
        $settings = CommentRealtime::settings($this->a);
        $path = self::API.'/broadcasting/auth';
        $this->postJson($path, ['socket_id' => '123.456', 'channel_name' => 'private-wrong'])->assertForbidden();
        $this->postJson($path, ['socket_id' => '123.456', 'channel_name' => 'private-'.$settings['channel']])->assertOk();
        DB::transaction(function () {
            CommentRealtime::notify($this->a, 'read');
            Queue::assertNothingPushed();
        });
        $this->assertSame(['event_id', 'account_id', 'type'], array_keys(Queue::pushed(BroadcastInstagramInbox::class)->sole()->data));
    }

    public function test_manual_sync_resumes_across_root_pages_and_skips_malformed_items(): void
    {
        config(['services.instagram.comment_requests' => 1]);
        $this->admin();
        $base = ['timestamp' => now()->toISOString(), 'text' => 'private', 'from' => ['id' => '11']];
        Http::fakeSequence()->push(['data' => [['id' => '88'] + $base, ['id' => 'bad']], 'paging' => ['next' => 'https://invalid.invalid', 'cursors' => ['after' => 'cursor']]])
            ->push(['data' => [['id' => '89'] + $base]]);
        $this->postJson(self::API.'/sync', ['media_id' => $this->media->id])->assertAccepted();
        $job = Queue::pushed(SyncInstagramComments::class)->sole();
        $job->handle(app(CommentImport::class));
        $this->getJson(self::API.'/sync-status')->assertJsonPath('data.state', 'partial');
        $job->handle(app(CommentImport::class));
        Http::assertSent(fn ($r) => ($r['after'] ?? null) === 'cursor');
        $this->assertDatabaseCount('instagram_comments', 2);
        $this->getJson(self::API)->assertJsonPath('counts.unanswered', 0);
    }

    public function test_partial_and_rate_limited_imports_never_delete_records(): void
    {
        $this->seedRoot();
        Http::fakeSequence()->push(['data' => [], 'partial' => true])->push([], 429);
        $cmd = 'instagram:comments-import --apply --media='.$this->media->id;
        $this->artisan($cmd)->assertFailed();
        $this->artisan($cmd)->expectsOutput('stop: rate_limited')->assertFailed();
        $this->artisan($cmd)->assertFailed();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('instagram_comments', 1);
    }

    public function test_out_of_order_reply_hydrates_parent_once_and_rejects_stale_events(): void
    {
        $events = app(InstagramWebhooks::class);
        $parent = '18446744073709551618';
        $entry = fn ($id) => ['id' => '11', 'time' => now()->timestamp, 'changes' => [['field' => 'comments', 'value' => ['id' => $id, 'parent_id' => $parent, 'text' => 'reply', 'media' => ['id' => '55']]]]];
        Http::fakeSequence()->push(['id' => $parent, 'media' => ['id' => '55'], 'timestamp' => now()->toISOString(), 'text' => 'root']);
        $events->accept([$entry('99'), $entry('99'), $entry('100')]);
        $events->recover();
        $jobs = Queue::pushed(ProcessInstagramWebhook::class);
        $this->assertCount(2, $jobs);
        $jobs->first()->handle($events);
        $root = InstagramComment::where('comment_id', $parent)->sole();
        $this->assertSame($parent, $root->comment_id);
        $this->assertSame(1, $root->replies()->count());
        $this->a->setInboxCredential(Str::random(48));
        $this->a->save();
        $jobs->last()->handle($events);
        $this->assertDatabaseHas('instagram_webhook_events', ['status' => 'failed', 'error' => 'account_mismatch']);
        $this->assertDatabaseCount('instagram_comments', 2);
        Http::assertSentCount(1);
    }

    public function test_reply_preview_resumes_without_writing_or_advancing_apply(): void
    {
        config(['services.instagram.comment_requests' => 1]);
        $root = ['id' => '88', 'timestamp' => now()->toISOString(), 'replies' => ['data' => [], 'paging' => ['next' => 'ignored', 'cursors' => ['after' => 'cursor']]]];
        Http::fakeSequence()->push(['data' => [$root]])->push(['data' => [['id' => '99', 'timestamp' => now()->toISOString()]]])->push(['data' => [$root]]);
        $cmd = 'instagram:comments-import --resume --media='.$this->media->id;
        $this->artisan($cmd)->expectsOutput('remaining: 1')->assertSuccessful();
        $this->artisan($cmd)->expectsOutput('replies: 1')->assertSuccessful();
        $this->assertDatabaseCount('instagram_comments', 0);
        $this->artisan($cmd.' --apply')->expectsOutput('remaining: 1')->assertSuccessful();
        $this->assertDatabaseCount('instagram_comments', 1);
    }

    public function test_a_stale_page_cannot_reverse_a_confirmed_moderation(): void
    {
        $this->admin();
        $root = $this->seedRoot();
        Http::fakeSequence()->push(['success' => true])->push(['data' => [['id' => '88', 'hidden' => false, 'timestamp' => now()->toISOString()]]]);
        $this->postJson(self::API.'/'.$root->id.'/hide', $this->input())->assertJsonPath('data.status', 'successful');
        app(CommentImport::class)->run($this->a, $this->media, true);
        $this->assertTrue($root->refresh()->hidden);
    }
}
