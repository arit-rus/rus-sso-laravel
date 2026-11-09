<?php

namespace Rus\Sso\Tests;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Rus\Sso\Events\SsoLoggedIn;
use Rus\Sso\Events\SsoLoggedOut;
use Rus\Sso\OidcClient;
use Rus\Sso\Sso;
use Rus\Sso\Tests\Fixtures\FakeIdp;
use Rus\Sso\Tests\Fixtures\User;

class SsoFlowTest extends TestCase
{
    public function test_login_redirects_to_sso_with_pkce(): void
    {
        $response = $this->get('/sso/login');

        $flow = session('sso.flow');
        $location = $response->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith(FakeIdp::ISSUER.'/protocol/openid-connect/auth?', $location);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('test-app', $q['client_id']);
        $this->assertSame('openid profile email university', $q['scope']);
        $this->assertSame($flow['state'], $q['state']);
        $this->assertSame($flow['nonce'], $q['nonce']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame(OidcClient::codeChallenge($flow['verifier']), $q['code_challenge']);
    }

    public function test_app_without_login_route_gets_one_that_goes_to_sso(): void
    {
        Route::middleware(['web', 'auth'])->get('/plain', fn () => 'plain page');

        $this->get('/plain')->assertRedirect(url('/login'));
        // ถาม SSO แบบเงียบก่อน — ยังไม่ได้ login SSO ก็ไปหน้า login ของ SSO
        $this->get('/login')->assertRedirect(route('sso.login', ['silent' => 1]));
        $this->get('/sso/login?silent=1');
        $this->get('/sso/callback?error=login_required&state='.session('sso.flow.state'))->assertRedirect(route('login'));
        $this->get('/login')->assertRedirect(route('sso.login'));
    }

    public function test_protected_route_redirects_guest_to_sso(): void
    {
        $this->get('/protected')->assertRedirect(route('sso.login'));
        $this->getJson('/protected')->assertStatus(401);
    }

    public function test_full_login_creates_user_and_tracks_session(): void
    {
        Event::fake([SsoLoggedIn::class]);

        $this->get('/protected');
        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce']);

        $this->get('/sso/callback?code=abc&state='.$flow['state'])
            ->assertRedirect(url('/protected'));

        $user = User::where('sso_sub', 'user-uuid-1')->first();
        $this->assertNotNull($user);
        $this->assertSame('สมชาย ใจดี', $user->name);
        $this->assertSame('somchai.j@rmutsb.ac.th', $user->email);
        $this->assertTrue(Auth::check());

        $this->assertSame('ENG', Sso::user()->orgCode);
        $this->assertSame(['student'], Sso::user()->roles);

        $row = DB::table('sso_sessions')->first();
        $this->assertSame('sid-1', $row->sid);
        $this->assertSame(session()->getId(), $row->session_id);

        // PKCE verifier ถูกส่งตอนแลก code
        $this->assertSame($flow['verifier'], $this->idp->tokenRequests[0]['code_verifier']);

        Event::assertDispatched(SsoLoggedIn::class);
        $this->get('/protected')->assertOk()->assertSee('secret page');
    }

    public function test_second_login_updates_existing_user(): void
    {
        $this->loginViaSso();
        $this->post('/sso/logout');
        $this->loginViaSso(['name' => 'สมชาย ใจดีมาก']);

        $this->assertSame(1, User::count());
        $this->assertSame('สมชาย ใจดีมาก', User::first()->name);
        $this->assertSame('user-uuid-1', User::first()->sso_sub);
    }

    public function test_callback_with_wrong_state_restarts_login(): void
    {
        $this->get('/sso/login');
        $this->get('/sso/callback?code=abc&state=wrong')->assertRedirect(route('sso.login'));
        $this->assertFalse(Auth::check());
    }

    public function test_callback_rejects_wrong_nonce(): void
    {
        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken('other-nonce');

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertStatus(502);
        $this->assertFalse(Auth::check());
    }

    public function test_callback_rejects_token_for_other_client(): void
    {
        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce'], ['aud' => 'other-app', 'azp' => 'other-app']);

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertStatus(502);
    }

    public function test_callback_rejects_token_signed_by_unknown_key(): void
    {
        [$otherKey] = FakeIdp::generateKey('evil');
        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->sign(
            ['iss' => FakeIdp::ISSUER, 'aud' => 'test-app', 'sub' => 'x', 'nonce' => $flow['nonce'], 'exp' => time() + 60],
            $otherKey,
            $this->idp->kid,
        );

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertStatus(502);
    }

    public function test_callback_handles_access_denied_and_login_required(): void
    {
        $this->get('/sso/login');
        $this->get('/sso/callback?error=access_denied')->assertStatus(403);

        $this->get('/sso/login');
        $this->get('/sso/callback?error=login_required')->assertRedirect(route('sso.login'));
    }

    public function test_allowed_roles_blocks_other_users(): void
    {
        config(['sso.allowed_roles' => ['staff']]);

        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce']);

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertStatus(403);
        $this->assertSame(0, User::count());
    }

    public function test_role_middleware(): void
    {
        $this->loginViaSso();
        $this->get('/admin')->assertStatus(403);

        $this->post('/sso/logout');
        $this->loginViaSso(['roles' => ['staff', 'hr-admin']]);
        $this->get('/admin')->assertOk();
    }

    public function test_logout_redirects_to_end_session(): void
    {
        $this->loginViaSso();
        $idToken = session('sso.id_token');

        // ส่ง session cookie แบบเบราว์เซอร์จริง เพื่อให้ logout ทำงานกับ session เดิม
        $location = $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/sso/logout')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith(FakeIdp::ISSUER.'/protocol/openid-connect/logout?', $location);
        $this->assertSame($idToken, $q['id_token_hint']);
        $this->assertSame('http://localhost/', $q['post_logout_redirect_uri']);
        $this->assertFalse(Auth::check());
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_backchannel_logout_destroys_app_session(): void
    {
        Event::fake([SsoLoggedOut::class]);

        $this->loginViaSso();
        $sessionId = session()->getId();
        session()->save();
        $file = config('session.files').'/'.$sessionId;
        $this->assertFileExists($file);

        $this->post('/sso/backchannel-logout', ['logout_token' => $this->idp->logoutToken()])
            ->assertOk()
            ->assertJson(['logged_out' => 1]);

        $this->assertFileDoesNotExist($file);
        $this->assertSame(0, DB::table('sso_sessions')->count());
        Event::assertDispatched(SsoLoggedOut::class, fn ($e) => $e->via === 'backchannel' && $e->sessionIds === [$sessionId]);
    }

    public function test_backchannel_logout_by_sub_when_no_sid(): void
    {
        $this->loginViaSso();

        $token = $this->idp->logoutToken(['sid' => null]);
        $this->post('/sso/backchannel-logout', ['logout_token' => $token])->assertJson(['logged_out' => 1]);
    }

    public function test_backchannel_logout_rejects_invalid_tokens(): void
    {
        $this->loginViaSso();

        $cases = [
            'missing' => null,
            'no event' => $this->idp->logoutToken(['events' => ['other' => new \stdClass]]),
            'has nonce' => $this->idp->logoutToken(['nonce' => 'n']),
            'wrong aud' => $this->idp->logoutToken(['aud' => 'other-app']),
            'wrong iss' => $this->idp->logoutToken(['iss' => 'https://evil.test']),
            'expired' => $this->idp->logoutToken(['exp' => time() - 3600]),
            'no sid/sub' => $this->idp->logoutToken(['sid' => null, 'sub' => null]),
            'bad signature' => $this->idp->sign(['iss' => FakeIdp::ISSUER, 'aud' => 'test-app', 'sid' => 'sid-1'], FakeIdp::generateKey('x')[0]),
        ];

        foreach ($cases as $name => $token) {
            $this->post('/sso/backchannel-logout', array_filter(['logout_token' => $token]))
                ->assertStatus(400);
            $this->assertSame(1, DB::table('sso_sessions')->count(), "case: $name");
        }
    }

    public function test_backchannel_logout_does_not_require_csrf(): void
    {
        // route ต้องไม่อยู่ใน group web (ไม่ผ่าน VerifyCsrfToken)
        $route = app('router')->getRoutes()->getByName('sso.backchannel-logout');
        $this->assertNotContains('web', $route->gatherMiddleware());
    }

    public function test_jwks_is_refreshed_when_key_rotates(): void
    {
        $this->get('/sso/login');
        // cache JWKS ชุดเก่า
        app(OidcClient::class)->decode($this->idp->logoutToken());

        // SSO หมุนกุญแจ
        [$this->idp->privateKey, $this->idp->jwk] = FakeIdp::generateKey('key-2');
        $this->idp->kid = 'key-2';

        $claims = app(OidcClient::class)->decode($this->idp->logoutToken());
        $this->assertSame('sid-1', $claims['sid']);
    }

    public function test_guest_is_rejected_by_default(): void
    {
        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce'], ['user_type' => 'guest', 'roles' => ['guest'], 'email' => null]);

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertForbidden();
        $this->assertSame(0, User::count());
    }

    public function test_guest_allowed_when_enabled(): void
    {
        config(['sso.allow_guests' => true]);
        $this->loginViaSso(['user_type' => 'guest', 'roles' => ['guest'], 'login_method' => 'thaid', 'email' => 'guest@example.com']);

        $this->assertTrue(Sso::user()->isGuest());
        $this->assertSame('thaid', Sso::user()->loginMethod);
    }

    public function test_login_method_defaults_to_password(): void
    {
        $this->loginViaSso();
        $this->assertSame('password', Sso::user()->loginMethod);
        $this->assertFalse(Sso::user()->isGuest());
    }

    public function test_allowed_login_methods_rejects_other_methods(): void
    {
        config(['sso.allowed_login_methods' => ['password', 'thaid']]);

        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce'], ['login_method' => 'line']);
        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertForbidden();

        $this->loginViaSso(['login_method' => 'thaid']);
        $this->assertTrue(Auth::check());
    }
}
