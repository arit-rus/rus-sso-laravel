<?php

namespace Rus\Sso\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Rus\Sso\Sso;
use Symfony\Component\HttpFoundation\Response;

/** ใช้: ->middleware('sso.role:hr-admin,staff') ผ่านเมื่อมี role ใด role หนึ่ง */
class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = Sso::user();

        if (! $user) {
            return app(Authenticate::class)->handle($request, $next);
        }

        if (! $user->hasRole(...$roles)) {
            abort(403, 'คุณไม่มีสิทธิ์เข้าถึงส่วนนี้');
        }

        return $next($request);
    }
}
