<?php

namespace Rus\Sso\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    // เหมือน App\Models\User ของ Laravel: sso_sub ไม่อยู่ใน fillable
    protected $fillable = ['name', 'email', 'password'];
}
