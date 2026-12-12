<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class DashboardOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const OVERVIEW = '/api/v1/dashboard/overview';

    private const LOGIN = '/api/v1/auth/login';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:4200'], 'cors.allowed_origins' => ['http://localhost:4200']]);
        $this->withHeader('Origin', 'http://localhost:4200')->withCredentials();
    }

    private function login(User $user): string
    {
        Auth::forgetGuards();
        $response = $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => 'password'])->assertOk();

        return $response->getCookie(config('session.cookie'), false)->getValue();
    }

    private function resume(string $cookie): void
    {
        Auth::forgetGuards();
        $this->withUnencryptedCookie(config('session.cookie'), $cookie);
    }

    public function test_first_login_and_restoration_do_not_expose_another_sessions_history(): void
    {
        $user = User::factory()->create();
        $first = Carbon::parse('2026-02-01 10:15:00', 'UTC');
        $this->travelTo($first);
        $sessionA = $this->login($user);
        $this->assertSame($first->toISOString(), $user->refresh()->last_login_at->toISOString());
        $this->resume($sessionA);
        $this->getJson(self::OVERVIEW)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
            'current_login_at' => $first->toISOString(), 'previous_login_at' => null,
            'website' => ['available' => false, 'visitors' => null, 'traffic' => null],
        ]]);

        $second = $first->copy()->addMinutes(10);
        $this->travelTo($second);
        // A second browser starts without the first browser's session cookie.
        $this->unencryptedCookies = [];
        $sessionB = $this->login($user);
        $this->travel(5)->minutes();
        $this->resume($sessionB);
        $this->getJson('/api/v1/auth/me')->assertOk();
        $this->resume($sessionB);
        $this->getJson(self::OVERVIEW)->assertOk()->assertJsonPath('data.previous_login_at', $first->toISOString())->assertJsonPath('data.current_login_at', $second->toISOString());
        $this->resume($sessionA);
        $this->getJson(self::OVERVIEW)->assertOk()->assertJsonPath('data.previous_login_at', null)->assertJsonPath('data.current_login_at', $first->toISOString());
        $this->assertSame($second->toISOString(), $user->refresh()->last_login_at->toISOString());
    }

    public function test_legacy_session_never_uses_another_login_as_its_own(): void
    {
        $user = User::factory()->create(['last_login_at' => now()->subDay()]);
        $this->actingAs($user)->getJson(self::OVERVIEW)->assertOk()
            ->assertJsonPath('data.current_login_at', null)
            ->assertJsonPath('data.previous_login_at', null);
    }

    public function test_rejected_logins_do_not_record_a_timestamp(): void
    {
        $user = User::factory()->create();
        $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => 'incorrect'])->assertUnprocessable();
        $user->is_active = false;
        $user->save();
        $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
        $this->assertNull($user->refresh()->last_login_at);
    }

    public function test_overview_requires_authorized_active_account(): void
    {
        $this->getJson(self::OVERVIEW)->assertUnauthorized();
        $user = User::factory()->create(['role' => 'administrator']);
        $session = $this->login($user);
        $this->resume($session);
        $this->getJson(self::OVERVIEW)->assertOk();
        $user->role = 'unknown';
        $user->save();
        $this->resume($session);
        $this->getJson(self::OVERVIEW)->assertForbidden();
        $user->is_active = false;
        $user->role = 'staff';
        $user->save();
        $this->resume($session);
        $this->getJson(self::OVERVIEW)->assertForbidden();
    }
}
