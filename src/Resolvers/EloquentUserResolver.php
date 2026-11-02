<?php

namespace Rus\Sso\Resolvers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Rus\Sso\Contracts\UserResolver;
use Rus\Sso\SsoUser;

/**
 * ผูกผู้ใช้ด้วย sub และอัปเดตข้อมูลทุกครั้งที่ login (just-in-time provisioning)
 */
class EloquentUserResolver implements UserResolver
{
    public function resolve(SsoUser $ssoUser): ?Authenticatable
    {
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = config('sso.user_model');
        $column = config('sso.identifier_column');

        // ไม่ใช้ firstOrNew(): ค่าจะถูกทิ้งถ้า model จำกัด $fillable (เช่น User ของ Laravel)
        $user = $model::query()->where($column, $ssoUser->sub)->first() ?? new $model;
        $user->forceFill([$column => $ssoUser->sub]);

        foreach (config('sso.attribute_map') as $attribute => $claim) {
            $value = $ssoUser->claim($claim);
            if ($value !== null) {
                $user->forceFill([$attribute => $value]);
            }
        }

        // ตาราง users ปกติของ Laravel บังคับ password — ใส่ค่าสุ่มที่ใช้ login ไม่ได้
        if (! $user->exists && Schema::hasColumn($user->getTable(), 'password') && empty($user->getAttribute('password'))) {
            $user->setAttribute('password', Hash::make(Str::random(64)));
        }

        $user->save();

        return $user;
    }
}
