<?php

namespace Rus\Sso;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Rus\Sso\Contracts\UserResolver;
use Rus\Sso\Http\Middleware\Authenticate;
use Rus\Sso\Http\Middleware\RequireRole;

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

        $router->aliasMiddleware('sso.auth', Authenticate::class);
        $router->aliasMiddleware('sso.role', RequireRole::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/sso.php' => config_path('sso.php')], 'sso-config');
        }
    }
}
