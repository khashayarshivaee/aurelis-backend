<?php

namespace Tests\Feature;

use App\Jobs\PublishInstagram;
use App\Jobs\SyncInstagramMedia;
use App\Models\InstagramAccount;
use App\Models\InstagramPublication;
use App\Models\User;
use App\Publishing\Publisher;
use App\Publishing\Uploads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InstagramPublishingTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/instagram/publishing/';

    private InstagramAccount $account;

    private User $admin;

    private string $delivery = '';

    private int $used = 0;

    private int $created = 0;

    private string $status = 'FINISHED';

    private int $publishes = 0;

    private bool $rejectMedia = false;

    private bool $rejectPublish = false;

    private bool $expired = false;

    private bool $ambiguous = false;

    private bool $transient = false;

    private string $type = 'BUSINESS';

    private string $facebookId = '123';

    private ?int $quotaTotal = 7;

    private bool $denyQuota = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        config(['services.instagram.version' => 'v24.0', 'sanctum.stateful' => ['localhost:4200'], 'app.url' => 'https://localhost', 'publishing.quota_mb' => 2048]);
        URL::forceScheme('https');
        $this->withHeader('Origin', 'http://localhost:4200');
        config(['queue.default' => 'redis']);
        Queue::fake();
        Storage::fake('publishing');
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['role' => 'administrator']);
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'publishing_token' => Str::random(50), 'instagram_user_id' => '123', 'username' => 'studio', 'status' => 'connected', 'access_token' => Str::random(50)])->save();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($this->expired) {
                return Http::response(['error' => ['code' => 190, 'error_subcode' => 463]], 400);
            }
            if ($this->transient) {
                return Http::response([], 503);
            }
            if (str_ends_with($path, '/media_publish')) {
                $this->publishes++;
                if ($this->rejectPublish) {
                    return Http::response(['error' => ['code' => 10, 'message' => 'private diagnostics']], 403);
                }
                if ($this->ambiguous) {
                    throw new \RuntimeException('private upstream error');
                }

                return Http::response(['id' => '999']);
            }
            if (str_ends_with($path, '/media')) {
                if ($this->rejectMedia) {
                    return Http::response(['error' => ['code' => 100, 'message' => 'private diagnostics '.$this->account->publishing_token]], 400);
                }
                $this->delivery = $request['image_url'] ?? $request['video_url'] ?? '';

                return Http::response(['id' => (string) (500 + ++$this->created)]);
            }
            if (str_ends_with($path, '/content_publishing_limit')) {
                if ($this->denyQuota) {
                    return Http::response(['error' => ['code' => 10]], 403);
                }

                return Http::response(['data' => [['config' => ['quota_total' => $this->quotaTotal], 'quota_usage' => $this->used]]]);
            }
            if ($request['fields'] === 'status_code') {
                return Http::response(['status_code' => $this->status]);
            }

            if ($path === '/v24.0/123' && parse_url($request->url(), PHP_URL_HOST) === 'graph.facebook.com') {
                return match ($request['fields']) {
                    'id,username' => Http::response(['id' => $this->facebookId, 'username' => 'studio']),
                    'id,account_type' => Http::response(['error' => ['code' => 100]], 400),
                    default => throw new \RuntimeException('Unexpected Facebook fields.'),
                };
            }
            if ($path === '/v24.0/me' && parse_url($request->url(), PHP_URL_HOST) === 'graph.instagram.com' && $request['fields'] === 'user_id,account_type') {
                return Http::response(['user_id' => '123', 'account_type' => $this->type]);
            }

            throw new \RuntimeException('Unexpected publishing request.');
        });
    }

    private function draft(string $type = 'post'): array
    {
        return $this->actingAs($this->admin)->postJson(self::BASE.'posts', ['identity' => $this->account->provider.':123:0', 'type' => $type, 'caption' => 'Gold #jewellery'])->assertSuccessful()->json('data');
    }

    private function action(array $p, string $action, array $fields = []): array
    {
        return $this->postJson(self::BASE.'posts/'.$p['id'].'/'.$action, ['revision' => $p['revision']] + $fields)->assertSuccessful()->json('data');
    }

    private function upload(array $p, bool $video = false): array
    {
        $portrait = in_array($p['type'], ['story', 'reel']);
        $file = UploadedFile::fake()->image('photo.jpg', 720, $portrait ? 1280 : 720);
        if ($video) {
            Process::fake(['*' => Process::result(output: json_encode(['streams' => [['codec_type' => 'video']]]))]);
            $file = UploadedFile::fake()->createWithContent('clip.mp4', file_get_contents(base_path('tests/Fixtures/sample.mp4')));
        }

        return $this->action($p, 'upload', ['file' => $file]);
    }

    private function step(int $seconds = 61): InstagramPublication
    {
        $this->travel($seconds)->seconds();
        $id = InstagramPublication::sole()->id;
        (new PublishInstagram($id))->handle(app(Publisher::class));

        return InstagramPublication::findOrFail($id);
    }

    public function test_permissions_and_account_isolation(): void
    {
        $this->getJson(self::BASE.'posts')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(self::BASE.'posts')->assertOk();
        $this->postJson(self::BASE.'posts')->assertForbidden();
        $this->getJson(self::BASE.'capabilities')->assertForbidden();
        $p = $this->upload($this->draft());
        $this->getJson(self::BASE.'posts/'.$p['id'])->assertJsonCount(2, 'data.events')->assertDontSee('path');
        $this->get(self::BASE.'assets/'.$p['assets'][0]['id'])->assertOk();
        $this->account->instagram_user_id = '345';
        $this->account->save();
        $this->getJson(self::BASE.'posts/'.$p['id'])->assertNotFound();
        $this->getJson(self::BASE.'assets/'.$p['assets'][0]['id'])->assertNotFound();
        $this->postJson(self::BASE.'posts/'.$p['id'].'/publish', $p)->assertNotFound();
    }

    public function test_uploads_order_validation_and_deletion(): void
    {
        $p = $this->draft('carousel');
        foreach ([UploadedFile::fake()->create('bad.php', 1, 'application/x-php'), UploadedFile::fake()->createWithContent('forged.mp4', '<?php echo 1;'), UploadedFile::fake()->image('not-jpeg.png', 32, 32)] as $file) {
            $this->postJson(self::BASE.'posts/'.$p['id'].'/upload', ['revision' => 1, 'file' => $file])->assertUnprocessable();
        }
        $p = $this->upload($this->upload($p));
        [$first, $second] = array_column($p['assets'], 'id');
        $p = $this->action($p, 'order', ['ids' => [$second, $first]]);
        $this->assertSame($second, $p['assets'][0]['id']);
        $this->assertCount(2, Storage::disk('publishing')->files());
        $p = $this->action($p, 'remove', ['asset_id' => $first]);
        $this->assertCount(1, $p['assets']);
        $p = $this->action($p, 'save', ['caption' => 'Edited']);
        $this->assertSame('Edited', $p['caption']);
        $this->action($p, 'delete');
        $this->getJson(self::BASE.'posts/'.$p['id'])->assertNotFound();
        $this->travel(8)->days();
        app(Uploads::class)->cleanup();
        $this->assertCount(0, Storage::disk('publishing')->files());
    }

    public function test_scheduling_calendar_cancellation_and_stale_edits(): void
    {
        $date = now('Asia/Dubai')->addDay();
        $draft = $this->upload($this->draft());
        $p = $this->action($draft, 'schedule', ['scheduled_at' => $date->format('Y-m-d\TH:i')]);
        $this->assertSame($date->copy()->utc()->toISOString(), $p['scheduled_at']);
        $this->getJson(self::BASE.'posts?from='.$date->toDateString().'&to='.$date->copy()->addDay()->toDateString())->assertJsonCount(1, 'data');
        $this->postJson(self::BASE.'posts/'.$p['id'].'/publish', $draft)->assertConflict();
        $this->step();
        $this->assertSame(0, $this->created);
        $this->action($p, 'cancel');
        $this->travel(2)->days();
        $this->assertSame('cancelled', $this->step()->status);
        $this->assertSame(0, $this->publishes);
    }

    public function test_due_recovery_lock_signed_delivery_polling_and_single_publish(): void
    {
        $this->action($this->upload($this->draft()), 'schedule', ['scheduled_at' => now('Asia/Dubai')->addMinute()->format('Y-m-d\TH:i')]);
        $this->travel(2)->minutes();
        PublishInstagram::recover();
        Queue::assertPushed(PublishInstagram::class);
        $lock = Cache::lock('publish:'.InstagramPublication::sole()->id, 130);
        $lock->get();
        $this->assertSame('scheduled', $this->step()->status);
        $lock->release();
        $this->assertSame('501', $this->step()->container_id);
        $this->assertStringStartsWith('https://', $this->delivery);
        Auth::forgetGuards();
        $this->get($this->delivery)->assertOk();
        $this->get($this->delivery.'x')->assertForbidden();
        $this->status = 'IN_PROGRESS';
        $this->assertSame(1, $this->step()->polls);
        $this->status = 'FINISHED';
        $this->assertSame('999', $this->step()->media_id);
        $this->step();
        $this->assertSame(1, $this->publishes);
        Queue::assertPushed(SyncInstagramMedia::class);
        $this->get($this->delivery)->assertNotFound();
        $this->travel(31)->minutes();
        $this->get($this->delivery)->assertForbidden();
    }

    public function test_account_replacement_blocks_worker(): void
    {
        $this->action($this->upload($this->draft()), 'publish');
        $this->account->increment('publishing_epoch');
        $this->assertSame('failed', $this->step()->status);
        $this->assertSame(0, $this->created);
    }

    public function test_retry_quota_expiration_and_ambiguous_response(): void
    {
        $this->action($this->upload($this->draft()), 'publish');
        $this->used = 7;
        $this->assertSame('failed', $this->step()->status);
        $this->assertSame(0, $this->created);
        $this->used = 0;
        $this->action(InstagramPublication::first()->toArray(), 'retry');
        $this->step();
        $this->status = 'EXPIRED';
        $this->assertSame('failed', $this->step()->status);
        $this->action(InstagramPublication::first()->toArray(), 'retry');
        $this->status = 'FINISHED';
        $this->ambiguous = true;
        $this->assertSame('502', $this->step()->container_id);
        $p = $this->step();
        $this->assertSame('needs_review', $p->status);
        $this->step();
        $this->assertSame(1, $this->publishes);
        $this->assertStringNotContainsString('private', $p->error);
        $this->postJson(self::BASE.'posts/'.$p->id.'/retry', ['revision' => $p->revision])->assertConflict();
    }

    private function useInstagramLogin(): void
    {
        $this->account->provider = 'instagram';
        $this->account->publishing_token = null;
        $this->account->save();
    }

    public function test_facebook_capabilities_use_supported_fields_and_existing_user_token(): void
    {
        $this->actingAs($this->admin)->getJson(self::BASE.'capabilities')->assertOk()
            ->assertJsonPath('data.types', ['post', 'reel', 'carousel', 'story'])
            ->assertJsonPath('data.used', 0)->assertJsonPath('data.total', 7)
            ->assertDontSee($this->account->publishing_token);
        Http::assertSentCount(2);
        foreach (['123' => 'id,username', '123/content_publishing_limit' => 'config,quota_usage'] as $path => $fields) {
            Http::assertSent(fn ($r) => $r->method() === 'GET'
                && strtok($r->url(), '?') === 'https://graph.facebook.com/v24.0/'.$path
                && $r['fields'] === $fields
                && $r->hasHeader('Authorization', 'Bearer '.$this->account->publishing_token));
        }
        $this->postJson(self::BASE.'posts', ['type' => 'story', 'identity' => 'facebook:123:1'])->assertConflict();
        $this->assertDatabaseCount('instagram_publications', 0);
    }

    #[TestWith(['jpg'])]
    #[TestWith(['mp4'])]
    #[TestWith(['mov'])]
    public function test_facebook_scheduled_story_delivers_original_once(string $extension): void
    {
        $image = $extension === 'jpg';
        if ($image) {
            $file = UploadedFile::fake()->image('photo.jpg', 720, 1280);
        } else {
            Process::fake(['*' => Process::result(output: json_encode(['streams' => [['codec_type' => 'video']]]))]);
            $file = UploadedFile::fake()->createWithContent("clip.$extension", file_get_contents(base_path("tests/Fixtures/sample.$extension")));
        }
        $hash = hash_file('sha256', $file->getPathname());
        $draft = $this->action($this->draft('story'), 'upload', ['file' => $file]);
        $this->assertNull($draft['caption']);
        $this->action($draft, 'schedule', ['scheduled_at' => now('Asia/Dubai')->addMinutes(2)->format('Y-m-d\TH:i')]);
        $this->assertSame('scheduled', $this->step()->status);
        $this->assertSame(0, $this->created);
        $this->assertSame('501', $this->step()->container_id);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v24.0/123/media'
            && $r->hasHeader('Authorization', 'Bearer '.$this->account->publishing_token)
            && $r['media_type'] === 'STORIES' && ! isset($r['caption'])
            && $r[$image ? 'image_url' : 'video_url'] === $this->delivery);
        $delivery = $this->get($this->delivery)->assertOk();
        $this->assertSame($hash, hash_file('sha256', $delivery->baseResponse->getFile()->getPathname()));
        $this->assertSame('published', $this->step()->status);
        $this->step();
        $this->assertSame(1, $this->created);
        $this->assertSame(1, $this->publishes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_facebook_story_rejection_is_sanitized_and_preserves_final_request_boundary(bool $final): void
    {
        $this->action($this->upload($this->draft('story')), 'publish');
        $this->rejectMedia = ! $final;
        $this->rejectPublish = $final;
        if ($final) {
            $this->step();
        }
        $story = $this->step();
        $this->assertSame($final ? 'needs_review' : 'failed', $story->status);
        $this->getJson(self::BASE.'posts/'.$story->id)->assertOk()->assertSee('Business account eligibility')
            ->assertDontSee('private diagnostics')->assertDontSee($this->account->publishing_token);
        $this->step();
        $this->assertSame($final ? 1 : 0, $this->publishes);
        $this->getJson(self::BASE.'capabilities')->assertOk()->assertJsonPath('data.types', ['post', 'reel', 'carousel', 'story']);
    }

    public function test_expired_facebook_publishing_token_blocks_queued_story(): void
    {
        $this->action($this->upload($this->draft('story')), 'publish');
        $this->expired = true;
        $this->getJson(self::BASE.'capabilities')->assertUnprocessable();
        $this->assertSame('failed', $this->step()->status);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_facebook_rejects_mismatched_identity_before_quota(): void
    {
        $this->facebookId = '456';
        $this->actingAs($this->admin)->getJson(self::BASE.'capabilities')->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_facebook_requires_publishing_permission_and_valid_quota(): void
    {
        $this->denyQuota = true;
        $this->actingAs($this->admin)->getJson(self::BASE.'capabilities')->assertUnprocessable();
        $this->denyQuota = false;
        $this->quotaTotal = null;
        $this->getJson(self::BASE.'capabilities')->assertStatus(502);
    }

    public function test_facebook_reel_uses_publishing_credential(): void
    {
        $this->action($this->upload($this->draft('reel'), true), 'publish');
        $this->step();
        $this->assertSame('published', $this->step()->status);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v24.0/123/media' && $r->hasHeader('Authorization', 'Bearer '.$this->account->publishing_token) && $r['media_type'] === 'REELS');
    }

    public function test_reel_with_instagram_login_and_backoff(): void
    {
        $this->useInstagramLogin();
        $this->action($this->upload($this->draft('reel'), true), 'publish');
        $this->transient = true;
        $this->assertSame(1, $this->step()->failures);
        $this->transient = false;
        $this->step();
        $this->assertSame('published', $this->step()->status);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.instagram.com/v24.0/123/media' && ($r['media_type'] ?? null) === 'REELS' && isset($r['video_url']));
    }

    public function test_mixed_carousel(): void
    {
        $this->action($this->upload($this->upload($this->draft('carousel')), true), 'publish');
        for ($i = 0; $i < 6; $i++) {
            $p = $this->step();
        }
        $this->assertSame('published', $p->status);
        Http::assertSent(fn ($r) => ($r['media_type'] ?? null) === 'CAROUSEL' && $r['children'] === '501,502');
        Http::assertSent(fn ($r) => ($r['media_type'] ?? null) === 'VIDEO' && ! isset($r['caption']));
    }

    public function test_business_story_and_limits(): void
    {
        $this->useInstagramLogin();
        $this->type = 'CREATOR';
        $this->actingAs($this->admin)->postJson(self::BASE.'posts', ['type' => 'story', 'identity' => 'instagram:123:0'])->assertUnprocessable();
        $this->type = 'BUSINESS';
        $this->action($this->upload($this->draft('story')), 'publish');
        $this->step();
        $this->assertSame('published', $this->step()->status);
        Http::assertSent(fn ($r) => ($r['media_type'] ?? null) === 'STORIES' && ! isset($r['caption']));
    }

    public function test_unavailable_grant_is_not_bypassed(): void
    {
        $this->account->publishing_token = null;
        $this->account->save();
        $this->actingAs($this->admin)->getJson(self::BASE.'capabilities')->assertUnprocessable();
        $this->postJson(self::BASE.'posts', ['identity' => 'facebook:123:0', 'type' => 'post'])->assertUnprocessable();
        $this->postJson(self::BASE.'posts', ['identity' => 'facebook:123:0', 'type' => 'story'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_video_story_with_instagram_login(): void
    {
        $this->useInstagramLogin();
        $this->action($this->upload($this->draft('story'), true), 'publish');
        $this->step();
        $this->assertSame('published', $this->step()->status);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.instagram.com/v24.0/123/media' && $r->hasHeader('Authorization', 'Bearer '.$this->account->access_token) && $r['media_type'] === 'STORIES' && isset($r['video_url']));
    }

    public function test_storage_quota_and_missing_video_stream_leave_no_file(): void
    {
        $this->useInstagramLogin();
        $draft = $this->draft('story');
        Process::fake(['*' => Process::result(output: json_encode(['streams' => [['codec_type' => 'audio']]]))]);
        $file = UploadedFile::fake()->createWithContent('clip.mp4', file_get_contents(base_path('tests/Fixtures/sample.mp4')));
        $this->postJson(self::BASE.'posts/'.$draft['id'].'/upload', ['revision' => 1, 'file' => $file])->assertUnprocessable();
        config(['publishing.quota_mb' => 0]);
        $this->postJson(self::BASE.'posts/'.$draft['id'].'/upload', ['revision' => 1, 'file' => UploadedFile::fake()->image('photo.jpg', 720, 1280)])->assertUnprocessable();
        $this->assertSame([], Storage::disk('publishing')->files());
    }

    public function test_recovery_after_final_request_marker_never_reposts(): void
    {
        $this->action($this->upload($this->draft()), 'publish');
        Queue::assertPushed(PublishInstagram::class, fn ($job) => $job->queue === 'instagram-publishing');
        $p = $this->step();
        $p->publish_requested_at = now();
        $p->save();
        $this->assertSame('needs_review', $this->step()->status);
        $this->assertSame(0, $this->publishes);
    }

    public function test_rescheduling_and_editing_release_old_deadline(): void
    {
        $p = $this->upload($this->draft());
        $date = now('Asia/Dubai')->addMinutes(2);
        $p = $this->action($p, 'schedule', ['scheduled_at' => $date->format('Y-m-d\TH:i')]);
        $p = $this->action($p, 'schedule', ['scheduled_at' => $date->addDay()->format('Y-m-d\TH:i')]);
        $this->assertSame('scheduled', $this->step(180)->status);
        $this->action($p, 'edit');
        $this->travel(2)->days();
        $this->assertSame('draft', $this->step()->status);
        app(Uploads::class)->cleanup();
        $this->assertCount(1, Storage::disk('publishing')->files());
    }

    public function test_poll_deadline_and_transient_budget_are_bounded(): void
    {
        $this->action($this->upload($this->draft()), 'publish');
        $this->status = 'IN_PROGRESS';
        $this->step();
        for ($i = 0; $i < 5; $i++) {
            $p = $this->step();
        }
        $this->assertSame('failed', $p->status);
        $this->action($p->toArray(), 'retry');
        $this->transient = true;
        for ($i = 0; $i < 4; $i++) {
            $p = $this->step(121);
        }
        $this->assertSame('failed', $p->status);
        $this->assertSame(0, $this->publishes);
    }

    public function test_deactivated_administrator_cannot_publish_queued_work(): void
    {
        $this->action($this->upload($this->draft()), 'publish');
        $this->admin->is_active = false;
        $this->admin->save();
        $this->assertSame('failed', $this->step()->status);
        $this->assertSame(0, $this->created);
    }

    public function test_queued_edit_and_invalid_schedule(): void
    {
        $p = $this->upload($this->draft());
        $this->postJson(self::BASE.'posts/'.$p['id'].'/schedule', ['revision' => $p['revision'], 'scheduled_at' => '2020-01-01T10:00'])->assertUnprocessable();
        $p = $this->action($p, 'publish');
        $this->action($p, 'edit');
        $this->assertSame('draft', $this->step()->status);
    }

    public function test_cleanup_removes_stale_interrupted_files_and_preserves_audit_metadata(): void
    {
        $p = $this->upload($this->draft());
        $this->action($p, 'cancel');
        $disk = Storage::disk('publishing');
        $orphan = Str::uuid().'.mp4';
        $disk->put($orphan, 'partial');
        touch($disk->path($orphan), now()->subDays(2)->timestamp);
        $fresh = Str::uuid().'.jpg';
        $disk->put($fresh, 'partial');
        app(Uploads::class)->cleanup();
        $disk->assertMissing($orphan);
        $disk->assertExists($fresh);
        $this->travel(8)->days();
        app(Uploads::class)->cleanup();
        $this->assertCount(0, InstagramPublication::sole()->assets);
        $this->assertDatabaseHas('publication_assets', ['position' => 1, 'kind' => 'image']);
        $this->getJson(self::BASE.'assets/'.$p['assets'][0]['id'])->assertNotFound();
    }

    public function test_unusual_jpeg_is_stored_byte_for_byte_with_server_selected_extension(): void
    {
        $file = UploadedFile::fake()->image('panorama.jpg', 1800, 120);
        $bytes = file_get_contents($file->getPathname());
        $p = $this->action($this->draft(), 'upload', ['file' => UploadedFile::fake()->createWithContent('pretend.mov', $bytes)]);
        $asset = InstagramPublication::sole()->assets()->sole();
        $this->assertStringEndsWith('.jpg', $asset->path);
        $this->assertSame($bytes, Storage::disk('publishing')->get($asset->path));
        $this->get(self::BASE.'assets/'.$p['assets'][0]['id'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    #[TestWith(['mp4', 'video/mp4'])]
    #[TestWith(['mov', 'video/quicktime'])]
    public function test_original_video_with_44100_hz_aac_reaches_private_and_signed_delivery(string $ext, string $mime): void
    {
        $binary = config('publishing.ffprobe');
        if (! Process::run([$binary, '-version'])->successful()) {
            $this->markTestSkipped('FFprobe is required for the real media integration test.');
        }
        $path = base_path("tests/Fixtures/sample.$ext");
        $probe = Process::run([$binary, '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=codec_name,sample_rate', '-of', 'json', $path]);
        $audio = json_decode($probe->output(), true)['streams'][0];
        $this->assertSame('aac', $audio['codec_name']);
        $this->assertSame('44100', $audio['sample_rate']);
        $bytes = file_get_contents($path);
        $file = UploadedFile::fake()->createWithContent('client-name.jpg', $bytes);
        $p = $this->action($this->draft('reel'), 'upload', ['file' => $file]);
        $asset = InstagramPublication::findOrFail($p['id'])->assets()->sole();
        $this->assertStringEndsWith('.'.$ext, $asset->path);
        $this->assertSame($bytes, Storage::disk('publishing')->get($asset->path));
        $this->get(self::BASE.'assets/'.$asset->id)->assertOk()->assertHeader('Content-Type', $mime);
        $this->action($p, 'publish');
        (new PublishInstagram($p['id']))->handle(app(Publisher::class));
        Auth::forgetGuards();
        $delivery = $this->get($this->delivery)->assertOk()->assertHeader('Content-Type', $mime);
        $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $delivery->baseResponse->getFile()->getPathname()));
    }

    public function test_meta_rejection_is_actionable_without_provider_diagnostics(): void
    {
        $this->action($this->upload($this->draft()), 'publish');
        $this->rejectMedia = true;
        $post = $this->step();
        $this->assertSame('failed', $post->status);
        $this->getJson(self::BASE.'posts/'.$post->id)->assertOk()->assertSee('original file')->assertDontSee('private diagnostics')->assertDontSee($this->account->publishing_token);
        $this->assertSame(0, $this->publishes);
    }

    public function test_same_account_schedule_survives_promotion_and_uses_only_unified_credential(): void
    {
        $this->action($this->upload($this->draft()), 'schedule', ['scheduled_at' => now('Asia/Dubai')->addMinute()->format('Y-m-d\TH:i')]);
        $token = Str::random(50);
        $this->account->forceFill(['unified_login' => true, 'connection_epoch' => 1, 'inbox_access_token' => $token, 'connection_snapshot' => ['features' => ['publishing' => 'granted', 'media' => 'available']]])->save();
        $before = count(Http::recorded());
        $this->assertSame('501', $this->step(121)->container_id);
        $this->assertSame('published', $this->step()->status);
        $this->step();
        $this->assertSame(1, $this->publishes);
        foreach (Http::recorded()->slice($before) as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$token));
            $this->assertStringStartsWith('https://graph.facebook.com/v24.0/', $request->url());
        }
    }
}
