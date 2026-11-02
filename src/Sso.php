<?php

namespace Rus\Sso;

/** ตัวช่วยอ่านข้อมูล SSO ของผู้ใช้ปัจจุบัน: Sso::user()?->orgCode */
class Sso
{
    public static function user(): ?SsoUser
    {
        $data = session('sso.user');

        if (! is_array($data) || empty($data['sub'])) {
            return null;
        }

        return SsoUser::fromClaims([
            'sub' => $data['sub'],
            'preferred_username' => $data['username'] ?? null,
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'person_id' => $data['person_id'] ?? null,
            'user_type' => $data['user_type'] ?? null,
            'org_unit' => $data['org_unit'] ?? null,
            'org_code' => $data['org_code'] ?? null,
            'roles' => $data['roles'] ?? [],
            'login_method' => $data['login_method'] ?? 'password',
        ]);
    }
}
