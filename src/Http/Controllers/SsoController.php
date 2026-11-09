<?php

namespace Rus\Sso\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Rus\Sso\Contracts\UserResolver;
use Rus\Sso\Events\SsoLoggedIn;
use Rus\Sso\Events\SsoLoggedOut;
use Rus\Sso\Exceptions\SsoException;
use Rus\Sso\OidcClient;
use Rus\Sso\SsoUser;

class SsoController extends Controller
{
    public function __construct(protected OidcClient $oidc) {}

    public function login(Request $request): RedirectResponse
    {
        // silent: มาจากหน้า login ของระบบ (Takeover) — ถาม SSO โดยไม่แสดงหน้า login
        $silent = $request->boolean('silent');
        // fresh: มาจาก "เปลี่ยนบัญชี" — บังคับกรอกรหัสผ่านใหม่
        $fresh = $request->boolean('fresh') || $request->query('prompt') === 'login';

        $flow = [
            'state' => Str::random(40),
            'nonce' => Str::random(40),
            'verifier' => Str::random(96),
            'silent' => $silent,
        ];

        $request->session()->put('sso.flow', $flow);
        if ($silent) {
            $request->session()->put('sso.silent_tried', now()->getTimestamp());
        }

        $extra = array_filter([
            'prompt' => $silent ? 'none' : ($fresh ? 'login' : null),
            'ui_locales' => 'th en',
        ]);

        return redirect()->away($this->oidc->authorizationUrl(
            $flow['state'], $flow['nonce'], $flow['verifier'], route('sso.callback'), $extra,
        ));
    }

    public function callback(Request $request, UserResolver $resolver): RedirectResponse
    {
        $flow = $request->session()->pull('sso.flow');

        // login เงียบแล้วยังไม่ได้ login SSO — กลับไปหน้า login เดิมของระบบ
        if (($flow['silent'] ?? false) && $request->query('error')) {
            return app('router')->has('login') ? redirect()->route('login') : redirect()->route('sso.login');
        }

        // Integration Spec หัวข้อ 11
        if ($error = $request->query('error')) {
            if ($error === 'login_required') {
                return redirect()->route('sso.login');
            }
            abort(403, $error === 'access_denied'
                ? 'คุณไม่มีสิทธิ์ใช้งานระบบนี้ กรุณาติดต่อผู้ดูแลระบบ'
                : 'เข้าสู่ระบบไม่สำเร็จ ('.$error.')');
        }

        if (! $flow || ! is_string($request->query('state')) || ! hash_equals($flow['state'], $request->query('state'))) {
            // state ไม่ตรง / หมดอายุ — เริ่ม login ใหม่
            return redirect()->route('sso.login');
        }

        try {
            $tokens = $this->oidc->exchangeCode((string) $request->query('code'), $flow['verifier'], route('sso.callback'));
            $claims = $this->oidc->verifyIdToken($tokens['id_token'], $flow['nonce']);
        } catch (SsoException $e) {
            Log::warning('[sso] '.$e->getMessage());
            abort(502, 'ไม่สามารถเชื่อมต่อระบบยืนยันตัวตนกลางได้ กรุณาลองใหม่อีกครั้ง');
        }

        $ssoUser = SsoUser::fromClaims($claims);

        if ($ssoUser->isGuest() && ! config('sso.allow_guests')) {
            abort(403, 'ระบบนี้สำหรับนักศึกษาและบุคลากรเท่านั้น');
        }

        $methods = config('sso.allowed_login_methods');
        if (is_array($methods) && ! in_array($ssoUser->loginMethod, $methods, true)) {
            // ขอให้เข้าสู่ระบบใหม่ด้วยวิธีที่ระบบนี้ยอมรับ (prompt=login บังคับแสดงหน้า login)
            abort(403, 'ระบบนี้ไม่รองรับการเข้าสู่ระบบด้วย '.$ssoUser->loginMethod
                .' กรุณาออกจากระบบแล้วเข้าสู่ระบบใหม่ด้วย '.implode(' หรือ ', $methods));
        }

        $allowed = config('sso.allowed_roles', []);
        if ($allowed && ! $ssoUser->hasRole(...$allowed)) {
            abort(403, 'คุณไม่มีสิทธิ์ใช้งานระบบนี้ กรุณาติดต่อผู้ดูแลระบบ');
        }

        $user = $resolver->resolve($ssoUser);
        if (! $user) {
            abort(403, 'คุณไม่มีสิทธิ์ใช้งานระบบนี้ กรุณาติดต่อผู้ดูแลระบบ');
        }

        $intended = $request->session()->pull('url.intended', config('sso.home') ?: '/');

        Auth::guard(config('sso.guard'))->login($user);
        $request->session()->regenerate();

        $request->session()->put('sso.user', $ssoUser->toArray());
        $request->session()->put('sso.id_token', $tokens['id_token']);
        $request->session()->put('sso.sid', $claims['sid'] ?? null);
        if ($flow['silent'] ?? false) {
            // แสดงครั้งเดียว: @include('rus-sso::banner')
            $request->session()->put('sso.banner', ['name' => $ssoUser->name, 'username' => $ssoUser->username]);
        }

        DB::table('sso_sessions')->insert([
            'sid' => $claims['sid'] ?? null,
            'sub' => $ssoUser->sub,
            'session_id' => $request->session()->getId(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        event(new SsoLoggedIn($user, $ssoUser));

        return redirect()->to($intended);
    }

    public function logout(Request $request): RedirectResponse
    {
        $idToken = $request->session()->get('sso.id_token');
        $sub = $request->session()->get('sso.user.sub');
        $sid = $request->session()->get('sso.sid');
        $sessionId = $request->session()->getId();

        Auth::guard(config('sso.guard'))->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        DB::table('sso_sessions')->where('session_id', $sessionId)->delete();
        event(new SsoLoggedOut($sub, $sid, 'user', [$sessionId]));

        $home = url(config('sso.home') ?: '/');
        // url('/') ตัด / ท้ายออก แต่ SSO เทียบ URI แบบตรงตัว — ลงทะเบียนไว้เป็น https://<app>/
        $redirect = config('sso.post_logout_redirect') ?: (parse_url($home, PHP_URL_PATH) ? $home : $home.'/');

        try {
            $endSession = $this->oidc->endSessionUrl($idToken, $redirect);
        } catch (SsoException) {
            $endSession = null;
        }

        return redirect()->away($endSession ?? $home);
    }

    /** "ไม่ใช่คุณ? เปลี่ยนบัญชี" — ออกจาก SSO แล้วไปหน้า login ของ SSO ให้กรอกบัญชีใหม่ */
    public function switchAccount(Request $request): RedirectResponse
    {
        $idToken = $request->session()->get('sso.id_token');
        DB::table('sso_sessions')->where('session_id', $request->session()->getId())->delete();

        Auth::guard(config('sso.guard'))->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        try {
            $endSession = $this->oidc->endSessionUrl($idToken, route('sso.login', ['fresh' => 1]));
        } catch (SsoException) {
            $endSession = null;
        }

        return redirect()->away($endSession ?? route('sso.login', ['fresh' => 1]));
    }

    /** OpenID Connect Back-Channel Logout 1.0 (Integration Spec หัวข้อ 6.2 ข.) */
    public function backchannelLogout(Request $request): JsonResponse
    {
        $token = $request->input('logout_token');

        if (! is_string($token) || $token === '') {
            return $this->backchannelError('ไม่มี logout_token');
        }

        try {
            $claims = $this->oidc->verifyLogoutToken($token);
        } catch (SsoException $e) {
            Log::warning('[sso] back-channel logout rejected: '.$e->getMessage());

            return $this->backchannelError($e->getMessage());
        }

        $query = DB::table('sso_sessions');
        ! empty($claims['sid'])
            ? $query->where('sid', $claims['sid'])
            : $query->where('sub', $claims['sub']);

        $sessionIds = $query->pluck('session_id')->all();
        $handler = app('session')->driver()->getHandler();

        foreach ($sessionIds as $id) {
            $handler->destroy($id);
        }

        DB::table('sso_sessions')->whereIn('session_id', $sessionIds)->delete();

        event(new SsoLoggedOut($claims['sub'] ?? null, $claims['sid'] ?? null, 'backchannel', $sessionIds));

        return response()->json(['logged_out' => count($sessionIds)])
            ->header('Cache-Control', 'no-store');
    }

    protected function backchannelError(string $message): JsonResponse
    {
        return response()->json(['error' => 'invalid_request', 'error_description' => $message], 400)
            ->header('Cache-Control', 'no-store');
    }
}
