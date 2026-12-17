<?php

namespace Tests\Feature;

use App\Models\InstagramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstagramAccountTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECT = '/api/v1/instagram/connect';

    private const STATUS = '/api/v1/instagram/status';

    private const ID = '17841401234567890';

    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['sanctum.stateful' => ['localhost:4200'], 'services.instagram.version' => 'v24.0']);
        $this->withHeader('Origin', 'http://localhost:4200');
        $this->credentials = ['instagram_user_id' => self::ID, 'access_token' => Str::random(50)];
    }

    private function administrator(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    public function test_guest_cannot_access_either_route(): void
    {
        $this->getJson(self::STATUS)->assertUnauthorized();
        $this->postJson(self::CONNECT, $this->credentials)->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_staff_can_read_but_not_configure(): void
    {
        $this->actingAs(User::factory()->create());
        $this->getJson(self::STATUS)->assertOk()->assertJsonPath('data.status', 'disconnected');
        $this->postJson(self::CONNECT, $this->credentials)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_inactive_admin_is_blocked(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => false]));
        $this->postJson(self::CONNECT, $this->credentials)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_invalid_input_rejected_before_provider_request(): void
    {
        $this->administrator();
        $this->postJson(self::CONNECT, ['instagram_user_id' => 'abc', 'access_token' => "bad\nvalue", 'token_expires_at' => '2020-01-01T00:00:00.000Z'])
            ->assertUnprocessable()->assertJsonValidationErrors(['instagram_user_id', 'access_token']);
        Http::assertNothingSent();
    }

    public function test_connection_verifies_identity_encrypts_token_and_returns_only_safe_fields(): void
    {
        $this->administrator();
        $this->freezeSecond();
        $token = $this->credentials['access_token'];
        Http::fake(['graph.instagram.com/*' => Http::response(['user_id' => self::ID, 'username' => 'atelier', 'access_token' => $token])]);
        $this->postJson(self::CONNECT, $this->credentials + ['token_expires_at' => now()->addDay()->format('Y-m-d\TH:i:s.v\Z')])
            ->assertCreated()->assertExactJson(['data' => [
                'method' => 'instagram', 'epoch' => 1, 'can_promote' => false, 'verified_at' => now()->toISOString(),
                'capabilities' => ['analytics' => 'unverified', 'comments' => 'unverified', 'inbox' => 'unsupported', 'media' => 'unverified', 'profile' => 'available', 'publishing' => 'unverified', 'webhooks' => 'not_configured'],
                'provider' => 'instagram', 'facebook_page_id' => null, 'facebook_page_name' => null, 'biography' => null, 'profile_picture_url' => null, 'followers_count' => null, 'follows_count' => null, 'media_count' => null,
                'status' => 'connected', 'instagram_user_id' => self::ID, 'username' => 'atelier',
                'token_expires_at' => null, 'last_synced_at' => now()->toISOString(),
            ]]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && str_starts_with($request->url(), 'https://graph.instagram.com/v24.0/me?') && ! str_contains($request->url(), $token) && $request->hasHeader('Authorization', 'Bearer '.$token));
        $this->assertStringNotContainsString($token, DB::table('instagram_accounts')->value('access_token'));
        $account = InstagramAccount::sole();
        $this->assertSame($token, $account->access_token);
        $this->assertArrayNotHasKey('access_token', $account->toArray());
        $this->assertNull($account->token_expires_at);
        $account->token_expires_at = now()->subDay();
        $account->save();
        $this->getJson(self::STATUS)->assertOk()->assertJsonPath('data.status', 'expired')->assertJsonMissingPath('data.access_token')->assertDontSee($token);
        Http::assertSentCount(1);
    }

    public function test_verification_failures_never_overwrite_an_account_or_leak_tokens(): void
    {
        $this->administrator();
        Log::spy();
        $token = $this->credentials['access_token'];
        Http::fakeSequence()->push(['user_id' => self::ID, 'username' => 'original'])
            ->push(['user_id' => '123', 'username' => 'different'])
            ->push(['error' => ['message' => $token]], 401)
            ->push(['error' => $token], 503)
            ->push(['username' => $token]);
        $this->postJson(self::CONNECT, $this->credentials)->assertCreated()->assertJsonPath('data.token_expires_at', null);
        foreach ([422, 422, 503, 502] as $status) {
            $this->postJson(self::CONNECT, $this->credentials)->assertStatus($status)->assertDontSee($token);
        }
        $this->assertSame('original', InstagramAccount::sole()->username);
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_provider_timeout_is_sanitized(): void
    {
        $this->administrator();
        Http::fake(['*' => Http::failedConnection($this->credentials['access_token'])]);
        $this->postJson(self::CONNECT, $this->credentials)->assertStatus(503)->assertDontSee($this->credentials['access_token']);
        $this->assertDatabaseCount('instagram_accounts', 0);
    }

    public function test_connection_requires_csrf_before_contacting_meta(): void
    {
        $this->administrator();
        $this->app['env'] = 'integration';
        $this->postJson(self::CONNECT, $this->credentials)->assertStatus(419);
        Http::assertNothingSent();
    }

    public function test_reconnection_rotates_credentials_and_keeps_one_account(): void
    {
        $this->administrator();
        Http::fakeSequence()->push(['user_id' => self::ID, 'username' => 'first'])
            ->push(['user_id' => self::ID, 'username' => 'second']);
        $this->postJson(self::CONNECT, $this->credentials)->assertCreated();
        $this->credentials['access_token'] = Str::random(50);
        $this->postJson(self::CONNECT, $this->credentials)->assertOk()->assertJsonPath('data.username', 'second');
        $this->assertSame($this->credentials['access_token'], InstagramAccount::sole()->access_token);
        $this->getJson(self::STATUS)->assertOk()->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.username', 'second')->assertJsonMissingPath('data.access_token');
        Http::assertSentCount(2);
    }

    public function test_rate_limit_blocks_repeated_verification(): void
    {
        $this->administrator();
        Http::fake(['*' => Http::response([], 401)]);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::CONNECT, $this->credentials)->assertUnprocessable();
        }
        $this->postJson(self::CONNECT, $this->credentials)->assertTooManyRequests();
        Http::assertSentCount(5);
    }

    public function test_mismatched_ids_require_explicit_confirmation_with_the_canonical_id(): void
    {
        $this->administrator();
        Http::fakeSequence()
            ->push(['id' => self::ID, 'user_id' => '123456', 'username' => 'atelier'])
            ->push(['id' => '987654', 'user_id' => '123456', 'username' => 'atelier']);
        foreach (['scoped_id', 'id_mismatch'] as $reason) {
            $this->postJson(self::CONNECT, $this->credentials)->assertUnprocessable()
                ->assertJsonPath('reason', $reason)
                ->assertJsonPath('verified_profile.instagram_user_id', '123456')
                ->assertJsonPath('verified_profile.username', 'atelier')
                ->assertDontSee($this->credentials['access_token']);
        }
        $this->assertDatabaseCount('instagram_accounts', 0);
    }

    public function test_provider_rejections_are_classified_without_returning_the_provider_message(): void
    {
        $this->administrator();
        $secret = $this->credentials['access_token'];
        $cases = [[190, 463, 'token_expired'], [190, 0, 'token_rejected'], [10, 0, 'permission_denied'], [100, 0, 'provider_rejected']];
        $sequence = Http::fakeSequence();
        foreach ($cases as [$code,$subcode]) {
            $sequence->push(['error' => ['message' => $secret, 'code' => $code, 'error_subcode' => $subcode]], 400);
        }
        foreach ($cases as [$code,$subcode,$reason]) {
            $this->postJson(self::CONNECT, $this->credentials)->assertUnprocessable()
                ->assertJsonPath('reason', $reason)->assertJsonPath('provider_code', $code)->assertDontSee($secret);
        }
    }

    public function test_reconnection_clears_legacy_expiry_and_ignores_client_dates(): void
    {
        $this->administrator();
        Http::fake(['*' => Http::response(['user_id' => self::ID, 'username' => 'atelier'])]);
        $this->postJson(self::CONNECT, $this->credentials)->assertCreated();
        $account = InstagramAccount::sole();
        $account->token_expires_at = now()->subDay();
        $account->save();
        $this->postJson(self::CONNECT, $this->credentials + ['token_expires_at' => 'invalid'])
            ->assertOk()->assertJsonPath('data.token_expires_at', null)->assertJsonPath('data.status', 'connected');
    }
}
