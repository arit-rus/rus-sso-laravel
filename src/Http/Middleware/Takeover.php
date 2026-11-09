<?php

namespace Rus\Sso\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Rus\Sso\OidcClient;
use Symfony\Component\HttpFoundation\Response;

/**
 * ทำให้ระบบที่มี login / logout ของตัวเองใช้ SSO ได้โดยไม่ต้องแก้โค้ด (เปิดด้วย sso.takeover)
 *
 * - GET หน้า login ของระบบ (route ชื่อ login): ถาม SSO แบบเงียบก่อน (prompt=none)
 *   login SSO อยู่แล้ว = เข้าระบบทันที · ไม่ได้ login = แสดงหน้า login เดิม (ถามซ้ำได้เมื่อพ้นช่วง silent_retry)
 * - POST logout ของระบบ (route ชื่อ logout): หลังระบบ logout ตามปกติ ส่งต่อไปออกจาก SSO ด้วย
 */
class Takeover
{
    public function handle(Request $request, Closure $next): Response
    {
        // ยังไม่ได้ตั้งค่า SSO (เช่น ติดตั้งแล้วแต่ยังไม่ใส่ .env, ชุดทดสอบของระบบ) — ทำงานเหมือนไม่มี package
        if (! config('sso.takeover') || empty(config('sso.issuer')) || empty(config('sso.client_id')) || ! $request->hasSession()) {
            return $next($request);
        }

        $route = $request->route()?->getName();

        if ($route === 'login' && $request->isMethod('GET') && $this->shouldTrySilent($request)) {
            return redirect()->route('sso.login', ['silent' => 1]);
        }

        if ($route === 'logout' && $request->isMethod('POST')) {
            return $this->logoutFromSso($request, $next);
        }

        return $next($request);
    }

    protected function shouldTrySilent(Request $request): bool
    {
        $session = $request->session();

        if (Auth::guard(config('sso.guard'))->check()) {
            return false;   // ระบบจัดการเอง (ปกติ redirect ไปหน้าแรก)
        }
        // กลับมาจาก SSO พร้อมข้อความผิดพลาด หรือฟอร์มรหัสผ่านเดิมกรอกผิด — ให้เห็นหน้า login
        if ($session->has('errors') || $session->has('sso.error')) {
            return false;
        }

        return now()->getTimestamp() - (int) $session->get('sso.silent_tried', 0) >= (int) config('sso.silent_retry', 30);
    }

    protected function logoutFromSso(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $idToken = $session->get('sso.id_token');
        $sessionId = $session->getId();

        $response = $next($request);

        if (! $idToken) {
            return $response;   // ไม่ได้เข้าผ่าน SSO
        }
        DB::table('sso_sessions')->where('session_id', $sessionId)->delete();

        // ปลายทางเดิมของระบบ (ปกติคือหน้าแรก) ต้องลงทะเบียนเป็น post-logout redirect URI
        $target = $response instanceof RedirectResponse ? $response->getTargetUrl() : url('/');
        if (! parse_url($target, PHP_URL_PATH)) {
            $target .= '/';
        }

        try {
            $endSession = app(OidcClient::class)->endSessionUrl($idToken, $target);
        } catch (\Throwable) {
            $endSession = null;
        }

        return $endSession ? redirect()->away($endSession) : $response;
    }
}
