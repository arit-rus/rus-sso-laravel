<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // จับคู่ session ของ SSO (sid) กับ session ของแอป เพื่อใช้ทำ back-channel logout
        Schema::create('sso_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('sid')->nullable()->index();
            $table->string('sub')->index();
            $table->string('session_id')->index();
            $table->string('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });

        $users = config('sso.users_table', 'users');
        $column = config('sso.identifier_column', 'sso_sub');

        // ใช้คอลัมน์เดิมของระบบ (SSO_MATCH_COLUMN) = ไม่แตะตาราง users
        if ($column === 'sso_sub' && Schema::hasTable($users) && ! Schema::hasColumn($users, $column)) {
            Schema::table($users, function (Blueprint $table) use ($column) {
                $table->string($column)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_sessions');

        $users = config('sso.users_table', 'users');
        $column = config('sso.identifier_column', 'sso_sub');

        if ($column === 'sso_sub' && Schema::hasTable($users) && Schema::hasColumn($users, $column)) {
            Schema::table($users, function (Blueprint $table) use ($column) {
                $table->dropUnique([$column]);
                $table->dropColumn($column);
            });
        }
    }
};
