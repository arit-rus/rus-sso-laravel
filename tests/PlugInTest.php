<?php

namespace Rus\Sso\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Rus\Sso\Tests\Fixtures\FakeIdp;
use Rus\Sso\Tests\Fixtures\User;

/**
 * ระบบเดิมที่มีผู้ใช้ หน้า login และ logout ของตัวเอง — ติดตั้ง package แล้วใช้ SSO ได้โดยไม่แก้โค้ด
 * (SSO_MATCH_COLUMN=username, middleware auth เดิม, ไม่แตะตาราง users)
 */
class PlugInTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('sso.identifier_column', 'username');
        $app['config']->set('sso.create_users', false);
    }

    protected function usersTableColumns($table): void
    {
        $table->string('username')->unique();
    }

    protected function setUp(): void
    {
        parent::setUp();

        User::forceCreate(['name' => 'ชื่อเดิม', 'username' => '6512345678', 'email' => 'old@rmutsb.ac.th', 'password' => 'x']);

        // หน้า login / logout / หน้าที่ต้อง login ของระบบเดิม
        Route::middleware('web')->get('/login', fn () => 'app login form')->name('login');
        Route::middleware('web')->post('/logout', function (Request $request) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/');
        })->name('logout');
        Route::middleware(['web', 'auth'])->get('/home', fn () => 'home of '.Auth::user()->username);
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_app_login_route_is_kept(): void
    {
        $this->get('/home')->assertRedirect('/login');   // หน้า login ของระบบ ไม่ถูกแทนที่
    }

    /** เปิดหน้าที่ต้อง login → หน้า login ของระบบ → SSO แบบเงียบ */
    private function startSilent(): array
    {
        $this->get('/home')->assertRedirect('/login');
        $this->get('/login')->assertRedirect(route('sso.login', ['silent' => 1]));
        $location = $this->get('/sso/login?silent=1')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        return [session('sso.flow'), $q];
    }

    public function test_users_table_is_not_changed(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'sso_sub'));
        $this->assertTrue(Schema::hasTable('sso_sessions'));
    }

    public function test_login_page_asks_sso_silently(): void
    {
        [, $q] = $this->startSilent();
        $this->assertSame('none', $q['prompt']);
    }

    public function test_existing_user_is_matched_by_username_and_sees_banner_once(): void
    {
        [$flow] = $this->startSilent();
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce'], ['name' => 'สมชาย ใจดี']);

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertRedirect(url('/home'));
        $this->assertSame(1, User::count());
        $this->assertSame('สมชาย ใจดี', User::first()->name);
        $this->get('/home')->assertOk()->assertSee('home of 6512345678');

        $this->assertSame('6512345678', session('sso.banner.username'));
        $html = view('rus-sso::banner')->render();
        $this->assertStringContainsString('เปลี่ยนบัญชี', $html);
        $this->assertSame('', trim(view('rus-sso::banner')->render()));   // แสดงครั้งเดียว
    }

    public function test_not_signed_in_to_sso_shows_app_login_without_loop(): void
    {
        [$flow] = $this->startSilent();

        $this->get('/sso/callback?error=login_required&state='.$flow['state'])->assertRedirect(route('login'));
        $this->get('/login')->assertOk()->assertSee('app login form');   // ไม่วนกลับไป SSO

        $this->travel(31)->seconds();
        $this->get('/login')->assertRedirect(route('sso.login', ['silent' => 1]));   // ถามใหม่เมื่อพ้นช่วง
    }

    public function test_unknown_user_is_rejected_when_create_users_is_off(): void
    {
        [$flow] = $this->startSilent();
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce'], ['preferred_username' => 'stranger']);

        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertStatus(403);
        $this->assertSame(1, User::count());
        $this->assertFalse(Auth::check());
    }

    public function test_app_logout_also_ends_sso_session(): void
    {
        [$flow] = $this->startSilent();
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce']);
        $this->get('/sso/callback?code=abc&state='.$flow['state']);
        $idToken = session('sso.id_token');

        $location = $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/logout')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith(FakeIdp::ISSUER.'/protocol/openid-connect/logout?', $location);
        $this->assertSame($idToken, $q['id_token_hint']);
        $this->assertSame('http://localhost/', $q['post_logout_redirect_uri']);
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_app_works_unchanged_before_sso_is_configured(): void
    {
        config(['sso.issuer' => '', 'sso.client_id' => null]);

        $this->get('/login')->assertOk()->assertSee('app login form');
        $this->actingAs(User::first())->post('/logout')->assertRedirect('/');
    }

    public function test_password_login_logout_is_untouched(): void
    {
        $this->actingAs(User::first())->post('/logout')->assertRedirect('/');
    }

    public function test_switch_account_logs_out_and_forces_password(): void
    {
        [$flow] = $this->startSilent();
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce']);
        $this->get('/sso/callback?code=abc&state='.$flow['state']);

        $location = $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/sso/switch')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame(route('sso.login', ['fresh' => 1]), $q['post_logout_redirect_uri']);
        $this->assertFalse(Auth::check());

        $next = $this->get('/sso/login?fresh=1')->headers->get('Location');
        parse_str(parse_url($next, PHP_URL_QUERY), $n);
        $this->assertSame('login', $n['prompt']);
    }
}
