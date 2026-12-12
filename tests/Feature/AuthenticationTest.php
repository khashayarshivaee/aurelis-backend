<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = '/api/v1/auth/login';

    private const ME = '/api/v1/auth/me';

    private const LOGOUT = '/api/v1/auth/logout';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:4200'], 'cors.allowed_origins' => ['http://localhost:4200']]);
        $this->withHeader('Origin', 'http://localhost:4200');
    }

    private function credentials(User $user): array
    {
        return ['email' => $user->email, 'password' => 'password'];
    }

    public function test_guest_and_untrusted_origin(): void
    {
        $this->get(self::ME)->assertUnauthorized();
        $this->getJson(self::ME)->assertUnauthorized();
        $this->postJson(self::LOGOUT)->assertUnauthorized();
        $this->withHeader('Origin', 'https://foreign.invalid')->postJson(self::LOGIN)->assertForbidden()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:4200');
    }

    public function test_failed_login_and_throttle(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $this->postJson(self::LOGIN, $this->credentials($user))->assertUnprocessable();
        $user->is_active = true;
        $user->save();
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('email');
        }
        $this->postJson(self::LOGIN, $this->credentials($user))->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_roles_and_revocation(): void
    {
        $staff = User::factory()->create();
        $this->assertFalse($staff->can('administrator'));
        $this->assertTrue(User::factory()->create(['role' => 'administrator'])->can('administrator'));
        $login = $this->postJson(self::LOGIN, $this->credentials($staff))->assertOk();
        $key = config('session.cookie');
        $this->withCredentials()->withUnencryptedCookie($key, $login->getCookie($key, false)->getValue());
        Auth::forgetGuards();
        $this->getJson(self::ME)->assertOk()->assertJsonPath('data.role', 'staff');
        $staff->is_active = false;
        $staff->save();
        Auth::forgetGuards();
        $this->getJson(self::ME)->assertForbidden();
        $this->assertGuest('web');
    }

    public function test_ionic_preflight_and_session(): void
    {
        $origin = 'http://localhost:8100';
        config(['sanctum.stateful' => ['localhost:8100'], 'cors.allowed_origins' => [$origin, 'http://localhost:4200']]);
        $this->withHeader('Origin', $origin);
        $this->options(self::LOGIN, [], [
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,x-xsrf-token',
            'Origin' => $origin,
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', $origin)->assertHeader('Access-Control-Allow-Credentials', 'true');
        $this->assertSessionRoundTrip();
    }

    public function test_https_subdomain_cookies(): void
    {
        $origin = 'https://admin.aurelis.ae';
        config(['sanctum.stateful' => ['admin.aurelis.ae'], 'cors.allowed_origins' => [$origin],
            'session.domain' => '.aurelis.ae', 'session.secure' => true, 'session.http_only' => true]);
        $this->withHeader('Origin', $origin)->withHeader('Sec-Fetch-Site', 'same-site');
        $response = $this->getJson('/sanctum/csrf-cookie')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', $origin);
        $session = $response->getCookie(config('session.cookie'), false);
        $this->assertTrue($session->isSecure());
        $this->assertTrue($session->isHttpOnly());
        $this->assertSame('lax', $session->getSameSite());
        $this->assertSame('.aurelis.ae', $session->getDomain());
        $csrf = $response->getCookie('XSRF-TOKEN', false);
        $this->assertFalse($csrf->isHttpOnly());
        $this->assertTrue($csrf->isSecure());
        $this->assertSame('.aurelis.ae', $csrf->getDomain());
        $this->assertSessionRoundTrip();
    }

    public function test_cookie_round_trip_with_real_csrf_checks(): void
    {
        $this->assertSessionRoundTrip();
    }

    private function assertSessionRoundTrip(): void
    {
        $this->app['env'] = 'integration';
        $key = config('session.cookie');
        $init = $this->getJson('/sanctum/csrf-cookie')->assertNoContent()->assertHeader('Access-Control-Allow-Credentials', 'true');
        $credentials = $this->credentials(User::factory()->create());
        $this->withCredentials()->withUnencryptedCookie($key, $init->getCookie($key, false)->getValue());
        $this->postJson(self::LOGIN, $credentials)->assertStatus(419);
        $login = $this->withHeader('X-XSRF-TOKEN', $init->getCookie('XSRF-TOKEN', false)->getValue())->postJson(self::LOGIN, $credentials)->assertOk()->assertJsonMissingPath('data.password');
        $this->assertNotSame($init->getCookie($key)->getValue(), $login->getCookie($key)->getValue());
        $this->withUnencryptedCookie($key, $login->getCookie($key, false)->getValue());
        Auth::forgetGuards();
        $this->getJson(self::ME)->assertOk()->assertJsonPath('data.email', $credentials['email']);
        Auth::forgetGuards();
        $logout = $this->withHeader('X-XSRF-TOKEN', $login->getCookie('XSRF-TOKEN', false)->getValue())->postJson(self::LOGOUT)->assertOk();
        $this->assertNotSame($login->getCookie('XSRF-TOKEN')->getValue(), $logout->getCookie('XSRF-TOKEN')->getValue());
        Auth::forgetGuards();
        $this->getJson(self::ME)->assertUnauthorized();
    }

    public function test_administrator_password_shorter_than_twelve_characters_is_rejected(): void
    {
        $password = Str::random(11);
        $this->artisan('aurelis:create-admin')
            ->expectsQuestion('Name', 'Test')
            ->expectsQuestion('Email', 'admin@example.test')
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_first_administrator_can_use_a_twelve_character_password(): void
    {
        $password = Str::random(12);
        $this->artisan('aurelis:create-admin')->expectsQuestion('Name', 'Test')->expectsQuestion('Email', 'admin@example.test')->expectsQuestion('Password', $password)->expectsQuestion('Confirm password', $password)->assertSuccessful();
        $user = User::sole();
        $this->assertTrue($user->can('administrator') && Hash::check($password, $user->password));
        $this->artisan('aurelis:create-admin')->assertFailed();
    }
}
