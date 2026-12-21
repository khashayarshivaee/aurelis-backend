<?php

namespace Tests\Feature;

use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\User;
use App\Services\Instagram\InboxReplies;
use App\Services\Instagram\InboxStore;
use App\Services\Instagram\ReplyMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InstagramReplyTest extends TestCase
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
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'instagram_user_id' => '11', 'username' => 'demo', 'access_token' => '', 'unified_login' => true, 'inbox_provider' => 'unified', 'inbox_access_token' => Str::random(52), 'connection_snapshot' => ['permissions' => ['instagram_manage_messages'], 'features' => ['inbox' => 'available', 'analytics' => 'missing_permission']], 'status' => 'connected'])->save();
        $this->account->refresh();
        $this->row = ['id' => 'thread', 'updated_time' => now()->subHour()->timestamp, 'participants' => ['data' => [['id' => '11'], ['id' => '22']]]];
        app(InboxStore::class)->save($this->account, $this->row, [], [['id' => 'in', 'from' => ['id' => '22'], 'to' => ['data' => [['id' => '11']]], 'message' => 'Hi', 'created_time' => $this->row['updated_time']]]);
        $this->thread = $this->account->conversations()->firstOrFail();
        $this->path = '/api/v1/instagram/inbox/conversations/'.$this->thread->id.'/messages';
        $this->input = ['text' => "سلام 💎\nHello", 'client_id' => (string) Str::uuid(), 'generation' => $this->account->inboxGeneration()];
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    public function test_only_administrators_in_current_scope(): void
    {
        $this->postJson($this->path, $this->input)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'staff']))->postJson($this->path, $this->input)->assertForbidden();
        $this->admin();
        $this->thread->scope = hash('sha256', 'other');
        $this->thread->save();
        $this->postJson($this->path, $this->input)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_unicode_text_idempotency_and_in_flight_duplicate(): void
    {
        $this->admin();
        $nested = null;
        Http::fake(function () use (&$nested) {
            $nested = $this->postJson($this->path, $this->input);

            return Http::response(self::ACCEPTED);
        });
        $this->getJson($this->path)->assertJsonPath('eligibility.can_reply', true);
        $this->postJson($this->path, $this->input)->assertOk()->assertJsonPath('data.status', 'sent')->assertDontSee('mid.1');
        $nested->assertJsonPath('data.status', 'sending');
        $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'sent');
        $this->postJson($this->path, ['text' => 'other'] + $this->input)->assertConflict();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v24.0/11/messages' && $r->method() === 'POST' && $r['recipient'] === ['id' => '22'] && $r['message'] === ['text' => $this->input['text']] && $r->hasHeader('Authorization', 'Bearer '.$this->account->inbox_access_token));
        $this->assertDatabaseMissing('instagram_messages', ['body' => $this->input['text']]);
        $this->getJson($this->path)->assertJsonPath('data.0.body', $this->input['text']);
        $this->travel(23)->hours();
        $this->getJson($this->path)->assertJsonPath('eligibility.reply_disabled_reason', 'closed');
    }

    public function test_validation(): void
    {
        $this->admin();
        foreach ([['text' => ' '], ['text' => "\u{200B}"], ['text' => str_repeat('💎', 251)], ['recipient_id' => '33'], ['url' => 'http://localhost']] as $input) {
            $this->postJson($this->path, $input + $this->input)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    #[TestWith(['self'])]
    #[TestWith(['invalid'])]
    #[TestWith(['expired'])]
    #[TestWith(['permission'])]
    #[TestWith(['unknown'])]
    #[TestWith(['closed'])]
    #[TestWith(['boundary'])]
    public function test_ineligible(string $case): void
    {
        $this->admin();
        match ($case) {
            'self','invalid' => $this->thread->contact()->update(['participant_id' => $case === 'self' ? '11' : 'handle']),
            'expired' => $this->account->forceFill(['inbox_token_expires_at' => now()->subMinute()])->save(),
            'permission' => $this->account->forceFill(['connection_snapshot' => ['features' => ['inbox' => 'missing_permission']]])->save(),
            'unknown' => $this->thread->messages()->update(['content_kind' => 'unsupported']),
            'closed','boundary' => $this->thread->messages()->update(['sent_at' => now()->subHours($case === 'closed' ? 25 : 24)]),
        };
        $this->postJson($this->path, $this->input)->assertConflict()->assertJsonPath('data.eligibility.can_reply', false);
        Http::assertNothingSent();
    }

    public function test_timeout_cannot_be_retried(): void
    {
        $this->admin();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('private');
        });
        foreach ([[], ['retry_attempt' => 1]] as $extra) {
            $this->postJson($this->path, $extra + $this->input)->assertJsonPath('data.status', 'unknown')->assertDontSee('private');
        }
        $this->assertSame(1, $calls);
    }

    public function test_only_explicit_attempt_retries_a_confirmed_rejection(): void
    {
        $this->admin();
        Http::fakeSequence()->push(['error' => ['code' => 100, 'message' => 'private']], 400)->push(self::ACCEPTED);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'failed')->assertDontSee('private');
        }
        $this->getJson('/api/v1/instagram/inbox/conversations')->assertJsonPath('counts.new_requests', 1)->assertJsonPath('counts.unanswered', 1);
        $this->postJson($this->path, ['retry_attempt' => 1] + $this->input)->assertJsonPath('data.status', 'sent');
        $this->getJson('/api/v1/instagram/inbox/conversations')->assertJsonPath('counts.new_requests', 0)->assertJsonPath('counts.unanswered', 0);
        Http::assertSentCount(2);
    }

    public function test_revocation(): void
    {
        $this->admin();
        Http::fake(fn () => Http::response(['error' => ['code' => 190]], 400));
        $this->postJson($this->path, $this->input)->assertJsonPath('data.reason', 'token_rejected');
        $this->assertSame('revoked', $this->account->refresh()->status);
    }

    public function test_rotation_during_dispatch_reconciles_only_exact_provider_id(): void
    {
        $this->admin();
        Http::fake(function () {
            $this->account->setInboxCredential(Str::random(52));
            $this->account->save();

            return Http::response(self::ACCEPTED);
        });
        $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'unknown');
        $this->assertDatabaseCount('instagram_messages', 1);
        $this->postJson($this->path, $this->input)->assertConflict();
        $this->syncOutgoing();
        $this->assertDatabaseHas('instagram_replies', ['status' => 'sent']);
    }

    private function syncOutgoing(): void
    {
        app(InboxStore::class)->save($this->account, $this->row, [], [['id' => 'mid.1', 'from' => ['id' => '11'], 'to' => ['data' => [['id' => '22']]], 'attachments' => ['data' => [['id' => 'asset', 'image_data' => ['width' => 10]]]], 'created_time' => now()->timestamp]]);
    }

    public function test_signed_image_cleanup_and_sync_deduplication(): void
    {
        $this->admin();
        $disk = Storage::fake('local');
        Http::fake(fn () => Http::response(self::ACCEPTED));
        unset($this->input['text']);
        $file = UploadedFile::fake()->createWithContent('customer.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        $this->post($this->path, $this->input + ['attachment' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'sent')->assertDontSee('signature');
        $url = Http::recorded()[0][0]['message']['attachment']['payload']['url'];
        $this->assertStringNotContainsString('customer', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(explode('?', $url)[0])->assertForbidden();
        $this->assertSame($file->getContent(), $disk->get($disk->allFiles()[0]));
        $this->syncOutgoing();
        $this->syncOutgoing();
        $this->assertDatabaseCount('instagram_messages', 2);
        $this->assertDatabaseCount('instagram_message_attachments', 1);
        $this->travel(15)->minutes();
        $this->get($url)->assertForbidden();
        app(ReplyMedia::class)->cleanup();
        $this->assertEmpty($disk->allFiles());
    }

    public function test_rejects_spoofed_unsupported_and_oversize_uploads(): void
    {
        $this->admin();
        unset($this->input['text']);
        foreach ([UploadedFile::fake()->createWithContent('fake.png', '<html>'), UploadedFile::fake()->createWithContent('test.pdf', '%PDF-1.4'), UploadedFile::fake()->create('big.mp4', 26000)] as $file) {
            $this->post($this->path, $this->input + ['attachment' => $file], ['Accept' => 'application/json'])->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_rate_limit(): void
    {
        $this->admin();
        Http::fake(fn () => Http::response(self::ACCEPTED));
        for ($i = 0; $i < 20; $i++) {
            $this->postJson($this->path, $this->input)->assertOk();
        }
        $this->postJson($this->path, $this->input)->assertTooManyRequests();
    }

    #[TestWith(['mp4', 'video/mp4'])]
    #[TestWith(['mov', 'video/quicktime'])]
    public function test_original_video(string $extension, string $mime): void
    {
        $this->admin();
        $disk = Storage::fake('local');
        Http::fake(fn () => Http::response(self::ACCEPTED));
        $bytes = file_get_contents(base_path('tests/Fixtures/sample.'.$extension));
        $file = new UploadedFile(base_path('tests/Fixtures/sample.'.$extension), 'upload', test: true);
        $this->post($this->path, $this->input + ['attachment' => $file], ['Accept' => 'application/json'])->assertUnprocessable();
        unset($this->input['text']);
        $this->post($this->path, $this->input + ['attachment' => $file], ['Accept' => 'application/json'])->assertJsonPath('data.status', 'sent');
        Http::assertSentCount(1);
        $media = Http::recorded()[0][0]['message']['attachment'];
        $this->assertSame('video', $media['type']);
        $this->get($media['payload']['url'])->assertOk()->assertHeader('Content-Type', $mime);
        $this->assertSame($bytes, $disk->get($disk->allFiles()[0]));
    }

    public function test_interruption_never_replays_a_send(): void
    {
        $this->admin();
        Http::fake(fn () => Http::response([], 503));
        $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'unknown');
        DB::table('instagram_replies')->update(['status' => 'sending', 'updated_at' => now()->subMinutes(3)]);
        InboxReplies::recover();
        $this->assertDatabaseHas('instagram_replies', ['status' => 'unknown']);
        $this->postJson($this->path, ['retry_attempt' => 1] + $this->input)->assertJsonPath('data.status', 'unknown');
        Http::assertSentCount(1);
    }

    public function test_missing_recipient_confirmation_waits_for_matching_provider_echo(): void
    {
        $this->admin();
        Http::fake(fn () => Http::response(['message_id' => 'mid.1']));
        $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'unknown');
        $this->syncOutgoing();
        $this->getJson($this->path)->assertJsonPath('replies.0.status', 'sent');
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    public function test_rechecks_window_after_reservation(): void
    {
        $this->admin();
        DB::listen(function ($event) {
            if (str_starts_with($event->sql, 'insert into "instagram_replies"')) {
                $this->travel(24)->hours();
            }
        });
        $this->postJson($this->path, $this->input)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.reason', 'eligibility');
        Http::assertNothingSent();
    }
}
