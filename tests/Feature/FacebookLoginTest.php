<?php

namespace Tests\Feature;

use App\Models\InstagramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FacebookLoginTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/instagram/';

    private const GRAPH = 'https://graph.facebook.com/v24.0/';

    private array $input;

    private array $page;

    private array $grants;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['sanctum.stateful' => ['localhost:4200'], 'services.instagram.version' => 'v24.0']);
        $this->withHeader('Origin', 'http://localhost:4200');
        $this->input = ['provider' => 'facebook', 'facebook_page_id' => '123', 'instagram_user_id' => '456', 'access_token' => Str::random(50)];
        $this->page = ['id' => '123', 'name' => 'Studio', 'instagram_business_account' => ['id' => '456', 'username' => 'studio'], 'access_token' => Str::random(60)];
        $this->grants = array_map(fn ($permission) => ['permission' => $permission, 'status' => 'granted'], ['instagram_basic', 'pages_read_engagement', 'pages_show_list']);
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    public function test_only_admins_can_discover_or_refresh(): void
    {
        foreach (['discover', 'refresh'] as $action) {
            $this->postJson(self::API.$action)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->create());
        foreach (['discover', 'refresh'] as $action) {
            $this->postJson(self::API.$action)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_discovery_uses_trusted_host_across_pages_and_excludes_secrets(): void
    {
        $this->admin();
        Http::fakeSequence()->push(['data' => $this->grants])
            ->push(['data' => [['id' => '9']], 'paging' => ['next' => 'https://example.invalid', 'cursors' => ['after' => 'cursor']]])
            ->push(['data' => [$this->page]]);
        $this->postJson(self::API.'discover', $this->input)->assertExactJson(['data' => [[
            'facebook_page_id' => '123', 'instagram_user_id' => '456', 'facebook_page_name' => 'Studio', 'username' => 'studio',
        ]]]);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::GRAPH.'me/accounts?') && str_contains($r->url(), 'after=cursor'));
        $this->assertDatabaseCount('instagram_accounts', 0);
    }

    public function test_missing_permission_and_forged_account_are_rejected(): void
    {
        $this->admin();
        $grants = $this->grants;
        $grants[0]['status'] = 'declined';
        Http::fakeSequence()->push(['data' => $grants])->push(['data' => $this->grants])->push(['data' => [$this->page]]);
        $this->postJson(self::API.'connect', $this->input)->assertUnprocessable()->assertJsonPath('reason', 'missing_permissions');
        $this->input['instagram_user_id'] = '789';
        $this->postJson(self::API.'connect', $this->input)->assertUnprocessable()->assertJsonPath('reason', 'page_mismatch');
        $this->assertDatabaseCount('instagram_accounts', 0);
    }

    private function connect(): void
    {
        $this->admin();
        $this->freezeSecond();
        Http::fake([self::GRAPH.'me/permissions*' => Http::response(['data' => $this->grants]),
            self::GRAPH.'me/accounts*' => Http::response(['data' => [$this->page]]),
            self::GRAPH.'456*' => Http::sequence()->push(['id' => '456', 'username' => 'studio', 'biography' => 'Design', 'profile_picture_url' => 'https://scontent.cdninstagram.com/photo', 'followers_count' => 3, 'follows_count' => 0, 'media_count' => 1])
                ->push(['id' => '456', 'username' => 'newname', 'followers_count' => 4])]);
        $this->postJson(self::API.'connect', $this->input)->assertCreated()->assertJsonPath('data.followers_count', 3)
            ->assertJsonPath('data.follows_count', 0)->assertJsonPath('data.media_count', 1)->assertJsonPath('data.biography', 'Design')
            ->assertJsonPath('data.profile_picture_url', fn ($url) => str_starts_with($url, '/api/v1/instagram/assets/facebook/456/profile/'))->assertDontSee('cdninstagram.com')->assertJsonPath('data.provider', 'facebook')
            ->assertJsonPath('data.token_expires_at', null)->assertDontSee($this->input['access_token'])->assertDontSee($this->page['access_token']);
    }

    public function test_publishing_user_credential_requires_grant_and_is_encrypted(): void
    {
        $this->grants[] = ['permission' => 'instagram_content_publish', 'status' => 'granted'];
        $this->connect();
        $account = InstagramAccount::sole();
        $this->assertSame($this->input['access_token'], $account->publishing_token);
        $this->assertArrayNotHasKey('publishing_token', $account->toArray());
        $this->assertStringNotContainsString($account->publishing_token, $account->getRawOriginal('publishing_token'));
    }

    public function test_page_credential_is_encrypted_and_reused_for_sync(): void
    {
        $this->connect();
        $this->assertNull(InstagramAccount::sole()->publishing_token);
        $this->assertSame($this->page['access_token'], InstagramAccount::sole()->access_token);
        $this->assertStringNotContainsString($this->page['access_token'], DB::table('instagram_accounts')->value('access_token'));
        $this->travel(2)->minutes();
        Http::fake([self::GRAPH.'me?*' => Http::response($this->page)]);
        $this->postJson(self::API.'refresh')->assertOk()->assertJsonPath('data.followers_count', 4)
            ->assertJsonPath('data.username', 'newname')->assertJsonPath('data.last_synced_at', now()->toISOString())->assertDontSee($this->page['access_token']);
        foreach (Http::recorded() as [$r]) {
            $user = str_contains($r->url(), '/me/');
            $this->assertSame('GET', $r->method());
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer '.($user ? $this->input : $this->page)['access_token']));
            $this->assertStringNotContainsString($this->page['access_token'], $r->url());
            $this->assertStringNotContainsString($this->input['access_token'], $r->url());
        }
    }

    public function test_transient_error_preserves_profile_and_expired_token_requires_reconnection(): void
    {
        $this->connect();
        Http::fake([self::GRAPH.'me?*' => Http::sequence()->push([], 503)->push(['error' => ['code' => 190, 'error_subcode' => 463, 'message' => $this->page['access_token']]], 400)]);
        $this->postJson(self::API.'refresh')->assertStatus(503);
        $this->assertSame('connected', InstagramAccount::sole()->status);
        $this->postJson(self::API.'refresh')->assertUnprocessable()->assertDontSee($this->page['access_token']);
        $this->getJson(self::API.'status')->assertJsonPath('data.status', 'expired')->assertJsonPath('data.username', 'studio');
        $this->postJson(self::API.'refresh')->assertConflict();
    }

    public function test_revoked_page_token_is_flagged(): void
    {
        $this->connect();
        Http::fake([self::GRAPH.'me?*' => Http::response(['error' => ['code' => 190]], 400)]);
        $this->postJson(self::API.'refresh')->assertUnprocessable();
        $this->assertSame('revoked', InstagramAccount::sole()->status);
    }

    public function test_changed_page_link_requires_reconnection_without_switching_profiles(): void
    {
        $this->connect();
        $this->page['instagram_business_account']['id'] = '789';
        Http::fake([self::GRAPH.'me?*' => Http::response($this->page)]);
        $this->postJson(self::API.'refresh')->assertUnprocessable()->assertJsonPath('reason', 'page_mismatch');
        $this->getJson(self::API.'status')->assertJsonPath('data.instagram_user_id', '456')->assertJsonPath('data.status', 'revoked');
    }

    public function test_switch_to_instagram_login_clears_page_and_can_refresh(): void
    {
        $this->connect();
        Http::fake(['graph.instagram.com/*' => Http::sequence()
            ->push(['user_id' => '789', 'username' => 'other'])
            ->push(['user_id' => '789', 'username' => 'other', 'followers_count' => 0, 'profile_picture_url' => 'https://example.invalid/profile'])]);
        $this->postJson(self::API.'connect', ['instagram_user_id' => '789', 'access_token' => Str::random(50)])
            ->assertOk()->assertJsonPath('data.facebook_page_id', null)->assertJsonPath('data.provider', 'instagram')
            ->assertJsonPath('data.followers_count', null)->assertJsonPath('data.biography', null);
        $this->postJson(self::API.'refresh')->assertOk()->assertJsonPath('data.followers_count', 0)->assertJsonPath('data.profile_picture_url', null);
    }
}
