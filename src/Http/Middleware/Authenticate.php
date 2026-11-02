<?php

namespace Rus\Sso\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** ใช้แทน middleware auth: ถ้ายังไม่ login ให้ไปหน้า SSO */
class Authenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard(config('sso.guard'))->check()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->guest(route('sso.login'));
    }
}
