<?php

namespace Rus\Sso;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Rus\Sso\Contracts\UserResolver;
use Rus\Sso\Http\Middleware\Authenticate;
use Rus\Sso\Http\Middleware\RequireRole;
use Rus\Sso\Http\Middleware\Takeover;

class SsoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sso.php', 'sso');

        $this->app->singleton(OidcClient::class, fn ($app) => new OidcClient(
            $app['config']->get('sso'),
            $app['cache.store'],
        ));

        $this->app->bind(UserResolver::class, fn ($app) => $app->make($app['config']->get('sso.user_resolver')));
    }

    public function boot(Router $router): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/sso.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'rus-sso');

        $router->aliasMiddleware('sso.auth', Authenticate::class);
        $router->aliasMiddleware('sso.role', RequireRole::class);
        // เพิ่มผ่าน Kernel: Kernel sync middleware group ทับ Router ตอนเริ่มรับ request
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        if (method_exists($kernel, 'appendMiddlewareToGroup')) {
            $kernel->appendMiddlewareToGroup('web', Takeover::class);
        }

        // middleware auth ของ Laravel: ระบบที่ไม่มี route ชื่อ login ให้ไปหน้า SSO
        // (ตัดสินตอนรับ request — route ของระบบอาจโหลดหลัง package)
        \Illuminate\Auth\Middleware\Authenticate::redirectUsing(function () use ($router) {
            if ($router->has('login')) {
                return route('login');
            }

            // ถามแบบเงียบก่อน — ไม่ได้ login SSO ค่อยแสดงหน้า login ของ SSO
            return config('sso.issuer') ? route('sso.login', ['silent' => 1]) : null;
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/sso.php' => config_path('sso.php')], 'sso-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/rus-sso')], 'sso-views');
        }
    }
}
