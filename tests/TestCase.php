<?php

namespace Rus\Sso\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Rus\Sso\SsoServiceProvider;
use Rus\Sso\Tests\Fixtures\FakeIdp;
use Rus\Sso\Tests\Fixtures\User;

abstract class TestCase extends Orchestra
{
    protected FakeIdp $idp;

    protected function getPackageProviders($app): array
    {
        return [SsoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('session.driver', 'file');
        $app['config']->set('session.files', sys_get_temp_dir().'/rus-sso-test-sessions');
        $app['config']->set('sso.issuer', FakeIdp::ISSUER);
        $app['config']->set('sso.client_id', 'test-app');
        $app['config']->set('sso.client_secret', 'secret');
        $app['config']->set('sso.user_model', User::class);
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        @mkdir(sys_get_temp_dir().'/rus-sso-test-sessions');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $this->usersTableColumns($table);
        });
        $this->artisan('migrate')->run();

        Route::middleware(['web', 'sso.auth'])->get('/protected', fn () => 'secret page');
        Route::middleware(['web', 'sso.role:hr-admin'])->get('/admin', fn () => 'admin page');

        $this->idp = new FakeIdp;
        $this->idp->fake();
    }

    /** คอลัมน์เพิ่มของตาราง users ในแต่ละชุดทดสอบ */
    protected function usersTableColumns($table): void {}

    /** ทำ flow login ครบจนได้ session ของผู้ใช้ */
    protected function loginViaSso(array $claimOverrides = []): void
    {
        $this->get('/sso/login');
        $flow = session('sso.flow');
        $this->idp->nextIdToken = $this->idp->idToken($flow['nonce'], $claimOverrides);
        $this->get('/sso/callback?code=abc&state='.$flow['state'])->assertRedirect();
    }
}
