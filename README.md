# rus/sso-laravel

เชื่อม Laravel 10–12 เข้ากับ RUS SSO ตาม [Integration Spec v1.0](https://github.com/arit-rus/rus-sso/blob/main/docs/INTEGRATION-SPEC.md)
ครอบคลุม Authorization Code + PKCE, การตรวจ ID Token ด้วย JWKS (รองรับการหมุนกุญแจ), การผูกผู้ใช้ด้วย `sub`,
role middleware และ **Back-channel Logout**

## ติดตั้ง (ประมาณ 15 นาที)

**1. เพิ่ม package** จาก repo private ของ org `arit-rus`

ครั้งแรกบนเครื่อง / server ที่จะติดตั้ง ให้ตั้ง token GitHub ที่อ่าน repo ของ `arit-rus` ได้
(fine-grained token สิทธิ์ Contents: Read-only เฉพาะ `arit-rus/rus-sso-laravel`)

```bash
composer config --global github-oauth.github.com <token>
```

แล้วเพิ่ม repository และติดตั้ง

```bash
composer config repositories.rus-sso-laravel vcs https://github.com/arit-rus/rus-sso-laravel.git
composer require rus/sso-laravel:^0.2
```

> ใน CI / Docker build ให้ส่ง token ผ่าน env `COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}'` แทนการเขียนลงไฟล์

**2. ตั้งค่า `.env`** (ขอ client จากทีม SSO ตาม [ONBOARDING.md](https://github.com/arit-rus/rus-sso/blob/main/docs/ONBOARDING.md))

```dotenv
SSO_ISSUER=https://sso.rmutsb.ac.th/realms/university
SSO_CLIENT_ID=hr-system
SSO_CLIENT_SECRET=xxxxxxxx
SESSION_DRIVER=database   # ต้องเป็น database / redis / file — ห้าม cookie (back-channel logout จะลบ session ไม่ได้)
```

**3. migrate** — สร้างตาราง `sso_sessions` และเพิ่มคอลัมน์ `sso_sub` ในตาราง `users`

```bash
php artisan migrate
```

**4. ใช้ middleware** แทน `auth`

```php
Route::middleware('sso.auth')->group(function () {
    Route::get('/dashboard', DashboardController::class);
});

Route::middleware('sso.role:hr-admin')->group(function () {
    // เฉพาะผู้ที่มี role hr-admin
});
```

ปุ่มออกจากระบบ:

```blade
<form method="POST" action="{{ route('sso.logout') }}">@csrf<button>ออกจากระบบ</button></form>
```

**5. แจ้ง URL เหล่านี้ให้ทีม SSO**

| รายการ | URL |
|---|---|
| Redirect URI | `https://<app>/sso/callback` |
| Post-logout redirect URI | `https://<app>/` |
| Back-channel logout URL | `https://<app>/sso/backchannel-logout` |

## Routes

| Method | Path | ชื่อ | หน้าที่ |
|---|---|---|---|
| GET | `/sso/login` | `sso.login` | เริ่ม login (`?prompt=login` บังคับใส่รหัสใหม่) |
| GET | `/sso/callback` | `sso.callback` | รับ code จาก SSO |
| GET/POST | `/sso/logout` | `sso.logout` | logout ทั้งแอปและ SSO |
| POST | `/sso/backchannel-logout` | `sso.backchannel-logout` | SSO สั่ง logout (ไม่ผ่าน CSRF) |

เปลี่ยน prefix ได้ด้วย `SSO_ROUTE_PREFIX`

## อ่านข้อมูลผู้ใช้

```php
use Rus\Sso\Sso;

auth()->user();          // model User ของระบบ (ผูกด้วย users.sso_sub)
Sso::user()->personId;   // รหัสนักศึกษา / บุคลากร
Sso::user()->userType;   // student | staff | faculty | guest
Sso::user()->orgCode;    // รหัสหน่วยงาน
Sso::user()->roles;      // ['staff', 'hr-admin']
Sso::user()->hasRole('hr-admin', 'hr-viewer');
Sso::user()->loginMethod;    // password | thaid | google | line
Sso::user()->isGuest();      // บุคคลภายนอก (login ด้วย ThaiD / LINE โดยไม่มีบัญชีมหาวิทยาลัย)
```

## บุคคลภายนอกและวิธีเข้าสู่ระบบ

ผู้ใช้เข้าสู่ระบบ SSO ได้ด้วยรหัสผ่าน, ThaiD, Google (อีเมลมหาวิทยาลัย) หรือ LINE
**สิทธิ์ (`roles`, `user_type`) มาจากบัญชีมหาวิทยาลัยเสมอ** ไม่ว่าจะเข้าสู่ระบบด้วยวิธีใด

| ตั้งค่า | ค่าเริ่มต้น | ความหมาย |
|---|---|---|
| `SSO_ALLOW_GUESTS` | `false` | บุคคลภายนอกได้ 403 — เปิดเฉพาะระบบที่ให้บริการคนนอก (ตาราง `users.email` ต้อง nullable เพราะ guest อาจไม่มีอีเมล) |
| `allowed_login_methods` | `null` (ทุกวิธี) | เช่น `['password', 'thaid']` สำหรับระบบที่ข้อมูลอ่อนไหว |

## ปรับแต่ง

```bash
php artisan vendor:publish --tag=sso-config
```

- `attribute_map` — คอลัมน์ใน `users` ที่อัปเดตจาก claim ทุกครั้งที่ login
- `allowed_roles` — จำกัดว่าใครเข้าระบบได้ (เช่น `['staff', 'faculty']`)
- `user_resolver` — ใส่ class ของตัวเองที่ implement `Rus\Sso\Contracts\UserResolver`
  เช่น ผูกกับตารางผู้ใช้เดิมด้วย `person_id` หรือปฏิเสธผู้ใช้ที่ไม่มีในระบบ (คืน `null`)

```php
class LegacyUserResolver implements UserResolver
{
    public function resolve(SsoUser $sso): ?Authenticatable
    {
        $user = Employee::where('emp_code', $sso->personId)->first();
        $user?->update(['sso_sub' => $sso->sub]);

        return $user; // null = ไม่มีสิทธิ์ใช้ระบบ
    }
}
```

## Events

- `Rus\Sso\Events\SsoLoggedIn` — `$user`, `$ssoUser`
- `Rus\Sso\Events\SsoLoggedOut` — `$sub`, `$sid`, `$via` (`user` | `backchannel`), `$sessionIds`

ใช้ทำ audit log ตามข้อกำหนดเก็บ log 90 วัน

## ย้ายจากระบบ login เดิม

1. ติดตั้งตามขั้นตอนด้านบน
2. ถ้าตาราง users เดิมไม่มี `sso_sub` ให้เขียน resolver ผูกด้วย `person_id` / username (ตัวอย่างด้านบน)
3. เปลี่ยน middleware `auth` → `sso.auth` และ route `login` เดิมให้ redirect ไป `sso.login`
4. ลบหน้า login / ลืมรหัสผ่านเดิมออก (Integration Spec หัวข้อ 3 ห้ามระบบรับรหัสผ่านเอง)

## ออกเวอร์ชันใหม่

ใช้ semantic versioning ผ่าน git tag (`v0.1.0`, `v0.2.0`, …) ระบบที่ติดตั้งด้วย `^0.1` จะได้ patch / minor ใหม่เมื่อรัน `composer update rus/sso-laravel`

## เปลี่ยนจาก v0.1

v0.2 ปฏิเสธบุคคลภายนอกเป็นค่าเริ่มต้น ถ้าระบบของคุณให้คนนอกใช้ ให้ตั้ง `SSO_ALLOW_GUESTS=true`

```bash
composer require rus/sso-laravel:^0.2
```

## ทดสอบ

```bash
composer install
vendor/bin/phpunit
```

ชุดทดสอบจำลอง SSO ด้วยกุญแจ RSA จริง ครอบคลุม flow login, PKCE, การปฏิเสธ token ปลอม/ผิด audience/ผิด nonce,
back-channel logout และการหมุนกุญแจ
