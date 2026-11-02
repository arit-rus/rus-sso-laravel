<?php

namespace Rus\Sso\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Rus\Sso\SsoUser;

interface UserResolver
{
    /**
     * หา (หรือสร้าง) ผู้ใช้ของระบบจากข้อมูล SSO
     * คืน null เพื่อปฏิเสธการเข้าใช้ระบบ
     */
    public function resolve(SsoUser $ssoUser): ?Authenticatable;
}
