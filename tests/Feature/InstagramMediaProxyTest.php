<?php

namespace Tests\Feature;

use App\Models\InstagramAccount;
use App\Models\InstagramMedia;
use App\Models\InstagramMediaChild;
use App\Models\User;
use App\Services\Instagram\AssetLinks;
use App\Services\Instagram\MetaCdn;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

class InstagramMediaProxyTest extends TestCase
{
    use RefreshDatabase;

    private InstagramAccount $account;

    private InstagramMedia $post;

    private InstagramMediaChild $child;

    private MetaCdn $cdn;

    private string $avatar;

    private string $video;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.instagram.proxy_streams' => 24, 'services.instagram.proxy_user_streams' => 12, 'sanctum.stateful' => ['localhost:4200'], 'cors.allowed_origins' => ['http://localhost:4200']]);
        $this->withHeader('Origin', 'http://localhost:4200');
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'instagram_user_id' => '123', 'provider' => 'facebook', 'username' => 'studio', 'access_token' => Str::random(50),
            'status' => 'connected', 'profile_picture_url' => 'https://scontent.cdninstagram.com/avatar?sig=private'])->save();
        $this->post = new InstagramMedia;
        $this->post->forceFill(['instagram_account_id' => $this->account->id, 'provider' => 'facebook', 'instagram_user_id' => '123', 'media_id' => '456', 'media_type' => 'VIDEO', 'kind' => 'reel',
            'media_url' => 'https://video.fbcdn.net/movie?sig=private', 'thumbnail_url' => 'https://img.fbcdn.net/preview', 'synced_at' => now()])->save();
        $this->child = new InstagramMediaChild;
        $this->child->forceFill(['instagram_media_id' => $this->post->id, 'position' => 0, 'media_id' => '789', 'media_type' => 'IMAGE', 'media_url' => 'https://img.fbcdn.net/slide', 'synced_at' => now()])->save();
        $this->avatar = AssetLinks::profile($this->account);
        $this->video = AssetLinks::media($this->post)['media_url'];
        $this->cdn = new class extends MetaCdn
        {
            public array $ips = ['8.8.8.8'];

            public array $fetches = [];

            public ResponseInterface $response;

            protected function resolve(string $host): array
            {
                return $this->ips;
            }

            protected function fetch(string $target, array $options): ResponseInterface
            {
                $this->fetches[] = [$target, $options];

                return $this->response;
            }
        };
        $this->app->instance(MetaCdn::class, $this->cdn);
    }

    private function login(): User
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    public function test_guest_inactive_and_unrelated_account_cannot_read_assets(): void
    {
        $this->get($this->avatar)->assertUnauthorized();
        $this->get($this->video)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_active' => false]));
        $this->getJson($this->avatar)->assertForbidden();
        $this->login();
        $this->get($this->avatar.'?url=https://example.invalid')->assertBadRequest();
        $this->get(str_replace('facebook', 'instagram', $this->video))->assertNotFound();
        $this->get(str_replace('/456/', '/abc/', $this->video))->assertNotFound();
        $this->get(str_replace('/456/', '/999/', $this->video))->assertNotFound();
        $this->get(str_replace('/789/', '/111/', AssetLinks::media($this->post, $this->child)['media_url']))->assertNotFound();
        $this->account->instagram_user_id = '234';
        $this->account->save();
        $this->get($this->video)->assertNotFound();
        $this->get(str_replace('/123/', '/234/', $this->video))->assertNotFound();
        $this->assertEmpty($this->cdn->fetches);
    }

    public function test_profile_thumbnail_child_and_analytics_only_return_authenticated_paths(): void
    {
        $this->login();
        $this->getJson('/api/v1/instagram/status')->assertJsonPath('data.profile_picture_url', $this->avatar)->assertDontSee('cdninstagram.com');
        $this->getJson('/api/v1/instagram/analytics/content')->assertJsonPath('data.0.media_url', $this->video)->assertDontSee('fbcdn.net');
        $this->getJson('/api/v1/instagram/media/456')->assertJsonPath('data.children.0.media_url', AssetLinks::media($this->post, $this->child)['media_url'])->assertDontSee('fbcdn.net');
        foreach ([$this->avatar, AssetLinks::media($this->post)['thumbnail_url'], AssetLinks::media($this->post, $this->child)['media_url']] as $path) {
            $this->cdn->response = new Response(200, ['Content-Type' => 'image/jpeg', 'Location' => 'https://example.invalid', 'X-Private' => 'secret'], 'image');
            $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Accel-Buffering', 'no')
                ->assertHeaderMissing('Location')->assertHeaderMissing('X-Private')->assertHeader('Access-Control-Allow-Credentials', 'true')->assertStreamedContent('image');
        }
        [$url,$options] = $this->cdn->fetches[0];
        $this->assertSame('https://8.8.8.8/avatar?sig=private', $url);
        $this->assertSame('scontent.cdninstagram.com', $options['ssl']['peer_name']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
        $this->assertSame(0, $options['http']['follow_location']);
        $this->assertStringNotContainsString($this->account->access_token, serialize($this->cdn->fetches));
    }

    public function test_public_dns_only_and_no_arbitrary_destinations(): void
    {
        $this->login();
        foreach (['127.0.0.1', '169.254.169.254', '10.1.1.2', '192.168.1.1', '100.64.0.1', '::1', '::ffff:127.0.0.1', '224.0.0.1'] as $ip) {
            $this->cdn->ips = ['8.8.8.8', $ip];
            $this->get($this->avatar)->assertStatus(502);
        }
        $this->cdn->ips = ['8.8.8.8'];
        foreach (['http://a.fbcdn.net/x', 'https://a.fbcdn.net:443/x', 'https://a.fbcdn.net.other.invalid/x', 'https://a.fbcdn.net@localhost/x', 'https://localhost/x', 'https://evilcdninstagram.com/x', 'https://a.fbcdn.net/x?access%5ftoken=abc', "https://a.fbcdn.net/\r\nX: bad", 'https://a.fbcdn.net/x#bad'] as $url) {
            $this->account->profile_picture_url = $url;
            $this->account->save();
            $this->get(AssetLinks::profile($this->account))->assertStatus(502);
        }
        $this->assertEmpty($this->cdn->fetches);
    }

    public function test_single_range_forwarding_and_safe_headers(): void
    {
        $this->login();
        foreach (['bytes=3-5', 'bytes=3-', 'bytes=-3'] as $range) {
            $this->cdn->response = new Response(206, ['Content-Type' => 'video/mp4', 'Content-Range' => 'bytes 3-5/6', 'Content-Length' => '3'], 'abc');
            $this->get($this->video, ['Range' => $range])->assertStatus(206)->assertHeader('Content-Range', 'bytes 3-5/6')
                ->assertHeader('Content-Length', '3')->assertHeader('Accept-Ranges', 'bytes')->assertStreamedContent('abc');
            $this->assertContains('Range: '.$range, $this->cdn->fetches[array_key_last($this->cdn->fetches)][1]['http']['header']);
        }
        $this->cdn->response = new Response(416, ['Content-Range' => 'bytes */6'], 'private');
        $this->get($this->video, ['Range' => 'bytes=7-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */6')->assertContent('');
        $this->cdn->response = new Response(206, ['Content-Type' => 'video/mp4', 'Content-Range' => 'bytes 4-5/6'], 'xx');
        $this->get($this->video, ['Range' => 'bytes=0-1'])->assertStatus(502);
    }

    public function test_multi_ranges_and_invalid_ranges_never_reach_the_cdn(): void
    {
        $this->login();
        foreach (['bytes=1-3,4-6', 'bytes=9-3', 'bytes=-0', 'bytes=-', 'items=1-2'] as $range) {
            $this->get($this->video, ['Range' => $range])->assertStatus(416);
        }
        $this->assertEmpty($this->cdn->fetches);
    }

    public function test_lazy_reads_hold_slots_only_during_streaming(): void
    {
        $user = $this->login();
        $calls = 0;
        $body = new PumpStream(function (int $size) use (&$calls) {
            $calls++;

            return $calls <= 3 ? str_repeat('x', $size) : false;
        });
        $this->cdn->response = new Response(200, ['Content-Type' => 'video/mp4'], $body);
        $response = $this->get($this->video)->assertOk()->assertStreamed();
        $this->assertSame(0, $calls);
        $lock = Cache::lock('instagram-stream:user:'.$user->id.':0', 5);
        $this->assertFalse($lock->get());
        $response->assertStreamedContent(str_repeat('x', 3 * 65536));
        $this->assertSame(4, $calls);
        $this->assertTrue($lock->get());
    }

    public function test_concurrency_limit_precedes_network_access(): void
    {
        $user = $this->login();
        foreach (range(0, 11) as $index) {
            Cache::lock('instagram-stream:user:'.$user->id.':'.$index, 10)->get();
        }
        $this->get($this->avatar)->assertStatus(429)->assertHeader('Retry-After', '2');
        $this->assertEmpty($this->cdn->fetches);
    }

    public function test_redirect_html_and_expired_assets_do_not_forward_provider_errors(): void
    {
        $this->login();
        foreach ([302 => 502, 403 => 410, 404 => 410, 429 => 503, 500 => 502, 200 => 502] as $status => $expected) {
            $this->cdn->response = new Response($status, ['Content-Type' => 'text/html', 'Location' => 'https://example.invalid'], 'secret');
            $this->get($this->avatar)->assertStatus($expected)->assertHeaderMissing('Location')->assertContent('');
        }
        $this->account->profile_picture_url = 'https://a.fbcdn.net/new';
        $this->account->save();
        $this->get($this->avatar)->assertGone();
    }

    public function test_session_cookie_authorizes_a_credentialed_subdomain_video_range(): void
    {
        $origin = 'https://admin.aurelis.ae';
        config(['sanctum.stateful' => ['admin.aurelis.ae'], 'cors.allowed_origins' => [$origin], 'session.domain' => '.aurelis.ae', 'session.secure' => true]);
        $this->withHeader('Origin', $origin)->withHeader('Referer', $origin.'/');
        $preflight = $this->options($this->video, [], ['Origin' => $origin, 'Access-Control-Request-Method' => 'GET', 'Access-Control-Request-Headers' => 'range'])
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', $origin)->assertHeader('Access-Control-Allow-Credentials', 'true');
        $this->assertStringContainsString('range', strtolower($preflight->headers->get('Access-Control-Allow-Headers')));
        $user = User::factory()->create(['role' => 'administrator']);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $cookie = config('session.cookie');
        $this->withUnencryptedCookie($cookie, $login->getCookie($cookie, false)->getValue());
        Auth::forgetGuards();
        $this->cdn->response = new Response(206, ['Content-Type' => 'video/mp4', 'Content-Range' => 'bytes 0-1/20'], 'ok');
        $this->get($this->video, ['Range' => 'bytes=0-1', 'Accept' => 'video/*'])->assertStatus(206)
            ->assertHeader('Access-Control-Allow-Origin', $origin)->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertStreamedContent('ok');
        $this->assertSame(['Host: video.fbcdn.net', 'Accept-Encoding: identity', 'Connection: close', 'Range: bytes=0-1'], $this->cdn->fetches[0][1]['http']['header']);
    }

    public function test_head_requests_and_global_limit_do_not_hold_user_slots(): void
    {
        $this->login();
        config(['services.instagram.proxy_streams' => 1, 'services.instagram.proxy_user_streams' => 1]);
        $this->cdn->response = new Response(200, ['Content-Type' => 'video/mp4', 'Content-Length' => '50', 'Accept-Ranges' => 'bytes']);
        $this->head($this->video)->assertOk()->assertHeader('Content-Length', '50')->assertContent('');
        $this->assertSame('HEAD', $this->cdn->fetches[0][1]['http']['method']);
        $global = Cache::lock('instagram-stream:global:0', 10);
        $this->assertTrue($global->get());
        $this->get($this->video)->assertStatus(429);
        $global->release();
        $this->cdn->response = new Response(200,['Content-Type' => 'image/jpeg'],'x');
        $this->get($this->avatar)->assertOk()->assertStreamedContent('x');
    }
}
