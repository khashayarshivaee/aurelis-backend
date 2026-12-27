<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramMedia;
use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use App\Models\InstagramMedia;
use App\Models\InstagramMediaChild;
use App\Models\InstagramMediaInsight;
use App\Models\User;
use App\Services\Instagram\AssetLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstagramMediaTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/media';

    private InstagramAccount $account;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['sanctum.stateful' => ['localhost:4200'], 'services.instagram.version' => 'v24.0', 'queue.default' => 'sync']);
        $this->withHeader('Origin', 'http://localhost:4200');
        $this->token = Str::random(50);
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'instagram_user_id' => '123', 'provider' => 'facebook', 'username' => 'studio', 'access_token' => $this->token, 'status' => 'connected'])->save();
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    private function sync(string $state = 'success', string $mode = 'full'): void
    {
        $this->postJson(self::API.'/sync', ['mode' => $mode])->assertAccepted()->assertJsonPath('data.state', $state)->assertDontSee($this->token);
    }

    private function commentsFixture(array $responses): int
    {
        $this->admin();
        $queue = Http::fakeSequence()->push(['data' => [
            ['id' => '501', 'media_type' => 'IMAGE', 'comments_count' => 3, 'timestamp' => '2025-11-02T03:00:00+0300'],
        ]]);
        foreach ($responses as $response) {
            $queue->push($response);
        }
        $this->sync();
        $this->account->refresh()->forceFill([
            'unified_login' => true, 'inbox_access_token' => $this->token,
            'connection_snapshot' => ['features' => ['comments' => 'available']],
        ])->save();

        return InstagramMedia::where('media_id', '501')->sole()->id;
    }

    public function test_comments_preview_then_idempotent_import_keeps_replies_and_privacy(): void
    {
        $base = ['timestamp' => '2025-11-02T04:00:00+0300', 'username' => 'example', 'text' => 'private sample 💎'];
        $next = ['next' => 'https://example.invalid/never', 'cursors' => ['after' => 'cursor1']];
        $root = ['id' => '601', 'hidden' => false, 'like_count' => 0, 'replies' => [
            'data' => [['id' => '602'] + $base], 'paging' => $next,
        ]] + $base;
        $sequence = [['data' => [$root]], ['data' => [['id' => '603'] + $base]]];
        $id = $this->commentsFixture([...$sequence, ...$sequence, ...$sequence]);
        $this->artisan('instagram:comments-import')->expectsOutput('replies: 2')->assertSuccessful();
        $this->assertDatabaseCount('instagram_comments', 0);
        foreach ([3, 0] as $expected) {
            $this->artisan('instagram:comments-import', ['--media' => $id, '--apply' => true])
                ->expectsOutput('inserted: '.$expected)->assertSuccessful();
        }
        $this->assertDatabaseCount('instagram_comments', 3);
        $reply = InstagramComment::where('comment_id', '603')->sole();
        $this->assertSame('601', $reply->parent_comment_id);
        $this->assertSame($base['text'], $reply->body);
        $this->assertNotSame($base['text'], $reply->getRawOriginal('body'));
        $this->assertFalse(InstagramComment::where('comment_id', '601')->sole()->hidden);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'example.invalid'));
    }

    public function test_comments_repeated_cursor_prevents_partial_import(): void
    {
        $paging = ['next' => 'https://example.invalid', 'cursors' => ['after' => 'same']];
        $id = $this->commentsFixture([
            ['data' => [['id' => '601', 'timestamp' => '2025-11-02T04:00:00+0300']], 'paging' => $paging],
            ['data' => [], 'paging' => $paging],
        ]);
        $this->artisan('instagram:comments-import', ['--media' => $id, '--apply' => true])
            ->expectsOutput('stop: invalid_page')->assertFailed();
        $this->assertDatabaseCount('instagram_comments', 0);
    }

    public function test_comments_apply_requires_explicit_media(): void
    {
        $this->artisan('instagram:comments-import', ['--apply' => true])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_cursor_traversal_carousels_metadata_and_confidentiality(): void
    {
        $this->admin();
        $paging = ['next' => 'https://example.invalid/?access_token='.$this->token, 'cursors' => ['after' => 'safe']];
        Http::fakeSequence()->push(['data' => [
            ['id' => '100', 'media_type' => 'CAROUSEL_ALBUM', 'timestamp' => '2025-11-02T03:00:00+0300', 'caption' => 'Gold', 'like_count' => 0],
        ], 'paging' => $paging])->push(['data' => [['id' => '101', 'media_type' => 'IMAGE', 'media_url' => 'https://a.cdninstagram.com/p']], 'paging' => $paging])
            ->push(['data' => [['id' => '102', 'media_type' => 'VIDEO']]])
            ->push(['data' => [['id' => '200', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'caption' => $this->token, 'thumbnail_url' => 'https://example.invalid/test', 'media_url' => 'https://a.fbcdn.net/?access_token='.$this->token]]]);
        $this->sync();
        $this->getJson(self::API.'/100')->assertOk()->assertJsonPath('data.children.1.media_id', '102')->assertJsonPath('data.kind', 'carousel')
            ->assertJsonPath('data.published_at', '2025-11-02T00:00:00.000000Z')->assertJsonPath('data.like_count', 0)->assertJsonPath('data.comments_count', null);
        $this->getJson(self::API.'/200')->assertJsonPath('data.kind', 'reel')->assertJsonPath('data.thumbnail_url', null)->assertJsonPath('data.media_url', null)->assertDontSee($this->token);
        foreach (Http::recorded() as $i => [$req]) {
            $this->assertSame('GET', $req->method());
            $this->assertTrue($req->hasHeader('Authorization', 'Bearer '.$this->token));
            $this->assertStringStartsWith('https://graph.facebook.com/v24.0/'.(in_array($i, [1, 2]) ? '100/children' : '123/media').'?', $req->url());
            $this->assertStringNotContainsString($this->token, $req->url());
            $this->assertSame($i > 1, str_contains($req->url(), 'after=safe'));
        }
        $this->assertSame(2, InstagramMediaChild::count());
    }

    public function test_instagram_login_incremental_and_full_sync_do_not_duplicate_or_delete(): void
    {
        $this->admin();
        $this->account->provider = 'instagram';
        $this->account->save();
        $a = ['id' => '12', 'media_type' => 'IMAGE'];
        $b = ['id' => '13', 'media_type' => 'VIDEO'];
        Http::fake(['https://graph.instagram.com/v24.0/me/media*' => Http::sequence()
            ->push(['data' => [$a, $a]])->push(['data' => [$b, $a + ['caption' => 'ignored']]])->push(['data' => [$a + ['caption' => 'updated']]]),
            'https://graph.instagram.com/v24.0/me?*' => Http::response(['user_id' => '123', 'media_count' => 1])]);
        $this->sync();
        $this->sync('success', 'incremental');
        $this->getJson(self::API.'/12')->assertJsonPath('data.caption', null);
        $this->sync();
        $this->getJson(self::API.'/12')->assertJsonPath('data.caption', 'updated');
        $this->getJson(self::API.'/13')->assertNotFound();
        $this->assertSame(2, InstagramMedia::count());
    }

    public function test_guest_staff_and_replaced_account_isolation(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->postJson(self::API.'/sync')->assertUnauthorized();
        $this->admin();
        Http::fakeSequence()->push(['data' => [['id' => '12', 'caption' => 'Private']]]);
        $this->sync();
        $this->actingAs(User::factory()->create());
        $this->getJson(self::API.'/12')->assertOk();
        $this->postJson(self::API.'/sync')->assertForbidden();
        $this->account->instagram_user_id = '456';
        $this->account->save();
        $this->getJson(self::API)->assertJsonCount(0, 'data')->assertDontSee('Private');
        $this->getJson(self::API.'/12')->assertNotFound();
        $this->getJson(self::API.'/bad')->assertNotFound();
        $this->getJson(self::API.'/sync-status')->assertJsonPath('data.total', 0);
    }

    public function test_database_filters_sorting_and_pagination(): void
    {
        $this->admin();
        $rows = [];
        foreach (range(1, 14) as $i) {
            $rows[] = ['id' => (string) $i, 'timestamp' => sprintf('2026-01-%02dT12:00:00Z', $i), 'caption' => $i === 2 ? 'Gold ring' : 'Silver', 'media_type' => $i === 3 ? 'VIDEO' : 'IMAGE'];
        }
        Http::fakeSequence()->push(['data' => $rows]);
        $this->sync();
        $this->getJson(self::API.'?page=2')->assertJsonCount(2, 'data')->assertJsonPath('data.0.media_id', '2');
        $this->getJson(self::API.'?from=2026-01-02&to=2026-01-04&sort=oldest&type=image')->assertJsonCount(2, 'data')->assertJsonPath('data.0.media_id', '2');
        $this->getJson(self::API.'?search=ring')->assertJsonCount(1, 'data');
        $this->getJson(self::API.'?sort=bad')->assertUnprocessable();
    }

    public function test_partial_error_rate_limit_and_expiry_preserve_last_commit(): void
    {
        $this->admin();
        Http::fakeSequence()->push(['data' => [['id' => '123', 'caption' => 'original']]])
            ->push(['data' => [['id' => '123', 'caption' => 'changed']], 'paging' => ['next' => 'url', 'cursors' => ['after' => 'abc']]])
            ->push([], 503)->push([], 429)->push(['error' => ['code' => 190, 'error_subcode' => 463, 'message' => $this->token]], 400);
        $this->sync();
        $last = $this->account->refresh()->media_synced_at;
        $this->travel(2)->minutes();
        $this->sync('failed');
        $this->getJson(self::API.'/sync-status')->assertJsonPath('data.processed', 1);
        $this->sync('rate_limited');
        $this->sync('expired');
        $this->assertSame('expired', $this->account->refresh()->status);
        $this->assertTrue($last->equalTo($this->account->media_synced_at));
        $this->assertSame('original', InstagramMedia::sole()->caption);
    }

    public function test_bad_cursor_and_invalid_media_id_are_rejected(): void
    {
        $this->admin();
        Http::fakeSequence()->push(['data' => [], 'paging' => ['next' => 'url', 'cursors' => ['after' => '../bad']]])->push(['data' => [['id' => '../bad']]])->push(['error' => ['code' => 190]], 400);
        $this->sync('failed');
        $this->sync('failed');
        $this->sync('revoked');
        $this->assertSame(0, InstagramMedia::count());
    }

    public function test_overlapping_sync_is_blocked_and_job_contains_no_credentials(): void
    {
        $this->admin();
        Queue::fake();
        $this->sync('queued');
        $this->postJson(self::API.'/sync')->assertConflict();
        Queue::assertPushed(SyncInstagramMedia::class, fn ($job) => ! str_contains(serialize($job), $this->token));
        Http::assertNothingSent();
    }

    public function test_reconnecting_while_importing_cannot_write_old_posts_to_new_account(): void
    {
        $this->admin();
        Http::fake(function () {
            $this->account->instagram_user_id = '456';
            $this->account->access_token = Str::random(50);
            $this->account->save();

            return Http::response(['data' => [['id' => '123', 'caption' => 'other account']]]);
        });
        $this->sync('idle');
        $this->assertDatabaseCount('instagram_media', 0);
        $this->assertNull($this->account->refresh()->media_synced_at);
    }

    public function test_carousel_refresh_is_idempotent_and_incomplete_results_do_not_delete_children(): void
    {
        $this->admin();
        $album = ['id' => '9007199254740993', 'media_type' => 'CAROUSEL_ALBUM'];
        $first = ['id' => '123', 'media_type' => 'IMAGE'];
        Http::fakeSequence()->push(['data' => [$album]])->push(['data' => [$first, ['id' => '456', 'media_type' => 'VIDEO']]])
            ->push(['data' => [$album]])->push(['data' => [$first + ['media_url' => 'https://scontent.fbcdn.net/example.jpg']]]);
        $this->sync();
        $this->sync();
        $this->getJson(self::API.'/9007199254740993')->assertJsonCount(2, 'data.children')
            ->assertJsonPath('data.children.0.media_url', fn ($url) => str_contains($url, '/children/123/original/'))->assertDontSee('fbcdn.net');
        $this->assertDatabaseCount('instagram_media', 1);
    }

    public function test_full_inventory_hides_missing_posts_but_preserves_history_and_restores_reappearing_media(): void
    {
        $this->admin();
        $reel = ['id' => '41', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'media_url' => 'https://scontent.fbcdn.net/movie.mp4'];
        $image = ['id' => '42', 'media_type' => 'IMAGE'];
        $album = ['id' => '43', 'media_type' => 'CAROUSEL_ALBUM'];
        $kept = ['id' => '44', 'media_type' => 'IMAGE'];
        $last = ['id' => '45', 'media_type' => 'IMAGE'];
        $paging = ['next' => 'https://example.invalid/next', 'cursors' => ['after' => 'page2']];
        Http::fakeSequence()
            ->push(['data' => [$reel, $image, $album, $kept, $last]])
            ->push(['data' => [['id' => '51', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent.fbcdn.net/image.jpg'], ['id' => '52', 'media_type' => 'VIDEO']]])
            ->push(['data' => [$kept], 'paging' => $paging])
            ->push(['data' => [$last]])
            ->push(['id' => '123', 'media_count' => 2])
            ->push(['data' => [$reel, $kept, $last]]);
        $this->sync();
        $original = InstagramMedia::where('media_id', '41')->sole();
        $parent = InstagramMedia::where('media_id', '43')->sole();
        $childUrl = AssetLinks::media($parent, $parent->children()->first())['media_url'];
        $url = AssetLinks::media($original)['media_url'];
        (new InstagramMediaInsight)->forceFill(['instagram_media_id' => $original->id, 'observations' => [], 'views' => 87, 'synced_at' => now()])->save();
        $this->postJson(self::API.'/sync')->assertAccepted()->assertJsonPath('data.state', 'success')->assertJsonPath('data.total', 2);
        $this->getJson(self::API)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        foreach (['41', '42', '43'] as $id) {
            $this->getJson(self::API.'/'.$id)->assertNotFound();
            $this->assertNotNull(InstagramMedia::where('media_id', $id)->sole()->unavailable_at);
        }
        $this->getJson($url)->assertNotFound();
        $this->getJson($childUrl)->assertNotFound();
        $this->assertDatabaseCount('instagram_media_children', 2);
        $this->getJson(self::API.'/45')->assertOk();
        $this->getJson('/api/v1/instagram/analytics/media/41')->assertOk()->assertJsonPath('data.metrics.views', 87)->assertJsonPath('data.media_url', null)->assertJsonPath('data.thumbnail_url', null);
        $this->sync();
        $this->getJson(self::API.'/41')->assertOk();
        $this->assertNull($original->refresh()->unavailable_at);
        $this->assertSame($original->id, InstagramMediaInsight::sole()->instagram_media_id);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_incremental_never_removes_and_empty_full_sync_requires_matching_account_count(): void
    {
        $this->admin();
        $item = ['id' => '80', 'media_type' => 'IMAGE'];
        Http::fakeSequence()->push(['data' => [$item]])->push(['data' => []])
            ->push(['data' => []])->push(['id' => '123', 'media_count' => 1])
            ->push(['data' => []])->push(['id' => '123', 'media_count' => 0])
            ->push(['data' => [$item]]);
        $this->sync();
        $this->sync('success', 'incremental');
        $this->getJson(self::API.'/80')->assertOk();
        $this->sync('failed');
        $this->getJson(self::API.'/80')->assertOk();
        $this->sync();
        $this->getJson(self::API.'/80')->assertNotFound();
        $this->sync('success', 'incremental');
        $this->getJson(self::API.'/80')->assertOk();
        $this->assertDatabaseCount('instagram_media', 1);
    }

    public function test_reconciliation_is_scoped_to_account_and_provider_and_ignores_url_expiry(): void
    {
        $this->admin();
        $item = ['id' => '81', 'media_type' => 'IMAGE'];
        Http::fakeSequence()->push(['data' => [$item + ['media_url' => 'https://a.fbcdn.net/example.jpg'], ['id' => '82', 'media_type' => 'VIDEO']]])
            ->push(['data' => [$item]])->push(['id' => '123', 'media_count' => 1]);
        $this->sync();
        $other = InstagramMedia::where('media_id', '82')->sole();
        $other->replicate()->forceFill(['provider' => 'instagram'])->save();
        $other->replicate()->forceFill(['instagram_user_id' => '456'])->save();
        $this->sync();
        $this->getJson(self::API.'/81')->assertOk()->assertJsonPath('data.media_url', null);
        $this->assertSame(2, InstagramMedia::where('media_id', '82')->whereNull('unavailable_at')->count());
        $this->assertNotNull($other->refresh()->unavailable_at);
    }

    public function test_partial_pagination_and_provider_failures_never_hide_saved_content(): void
    {
        $this->admin();
        $page = ['data' => [['id' => '91', 'media_type' => 'IMAGE']]];
        $paging = ['next' => 'https://example.invalid/next', 'cursors' => ['after' => 'a']];
        $more = $page + ['paging' => $paging];
        Http::fakeSequence()->push(['data' => [['id' => '90', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS']]])
            ->push($more)->push([], 503)
            ->push($more)->push([], 429)
            ->push($more)->push($more)
            ->push($page + ['paging' => ['next' => 'next']])
            ->push($page, 206)
            ->push($page + ['paging' => ['has_more' => true]])
            ->push($page + ['partial' => true])
            ->push($page + ['summary' => ['total_count' => 2]])
            ->push($page)->push(['id' => '456', 'media_count' => 1])
            ->push($more)->push(['error' => ['code' => 10]], 403);
        $this->sync();
        $before = $this->account->refresh()->media_synced_at;
        $this->travel(2)->minutes();
        foreach (['failed', 'rate_limited', 'failed', 'failed', 'failed', 'failed', 'failed', 'failed', 'failed', 'revoked'] as $state) {
            $this->travel(2)->minutes();
            $this->sync($state);
            $this->assertNull(InstagramMedia::sole()->unavailable_at);
            $this->assertTrue($before->equalTo($this->account->refresh()->media_synced_at));
        }
    }
}
