<?php

use Illuminate\Support\Facades\Route;
use Rus\Sso\Http\Controllers\SsoController;

Route::prefix(config('sso.route_prefix', 'sso'))->name('sso.')->group(function () {
    Route::middleware('web')->group(function () {
        Route::get('login', [SsoController::class, 'login'])->name('login');
        Route::get('callback', [SsoController::class, 'callback'])->name('callback');
        Route::match(['get', 'post'], 'logout', [SsoController::class, 'logout'])->name('logout');
        Route::post('switch', [SsoController::class, 'switchAccount'])->name('switch');
    });

    // SSO server เรียกตรง: ไม่มี session / CSRF (Integration Spec หัวข้อ 6.2 ข.)
    Route::post('backchannel-logout', [SsoController::class, 'backchannelLogout'])->name('backchannel-logout');
});
