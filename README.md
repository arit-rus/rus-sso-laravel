# rus/sso-laravel

เชื่อม Laravel 12+ (PHP 8.2+) เข้ากับ RUS SSO ตาม [Integration Spec v1.0](https://github.com/arit-rus/rus-sso/blob/main/docs/INTEGRATION-SPEC.md)
ติดตั้งแล้วระบบเดิมใช้ SSO ได้ทันที **โดยไม่ต้องแก้โค้ด**: middleware `auth`, `Auth::user()`, ระบบสิทธิ์ และหน้า login / logout เดิมทำงานต่อ

- เปิดหน้าที่ต้อง login → ถาม SSO แบบเงียบ — login SSO อยู่แล้วเข้าได้ทันที ไม่อย่างนั้นแสดงหน้า login (ของระบบ หรือของ SSO)
- กด logout ของระบบ → ออกจาก SSO ด้วย · logout ที่ระบบอื่น / ผู้ดูแลสั่ง → ระบบนี้ออกด้วย (back-channel logout)
- Authorization Code + PKCE, ตรวจ ID Token ด้วย JWKS (รองรับการหมุนกุญแจ)

## ติดตั้ง (ประมาณ 5 นาที)

**1. เพิ่ม package** (ครั้งแรกบน server ต้องตั้ง token ที่อ่าน repo `arit-rus/rus-sso-laravel` ได้)

```bash
composer config --global github-oauth.github.com <token>
composer config repositories.rus-sso-laravel vcs https://github.com/arit-rus/rus-sso-laravel.git
composer require rus/sso-laravel:^0.3
```

> CI / Docker build: ส่ง token ผ่าน `COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}'`

**2. ตั้งค่า `.env`** — ค่า 3 บรรทัดแรกได้จากผู้ดูแล SSO ตอนลงทะเบียนระบบ

```dotenv
SSO_ISSUER=https://sso.rmutsb.ac.th/realms/university
SSO_CLIENT_ID=hr-system
SSO_CLIENT_SECRET=xxxxxxxx

# ระบบที่มีผู้ใช้อยู่แล้ว: คอลัมน์ในตาราง users ที่ตรงกับ username ของ AD (ไม่แก้ตาราง users)
SSO_MATCH_COLUMN=username
# ไม่สร้างผู้ใช้ใหม่ — เข้าได้เฉพาะคนที่มีในระบบแล้ว
SSO_CREATE_USERS=false
```

`SESSION_DRIVER` ต้องเป็น `database` / `redis` / `file` (ไม่ใช่ `cookie` — back-channel logout ลบ session ไม่ได้)

**3. migrate** — สร้างตาราง `sso_sessions` (ตั้ง `SSO_MATCH_COLUMN` แล้ว = ไม่แตะตาราง `users`)

```bash
php artisan migrate
```

เสร็จแล้ว ไม่ต้องแก้ route, controller หรือ view

**4. แจ้ง URL ให้ผู้ดูแล SSO**

| รายการ | URL |
|---|---|
| Redirect URI | `https://<app>/sso/callback` |
| Post-logout redirect URI | `https://<app>/` และ `https://<app>/sso/login?fresh=1` |
| Back-channel logout URL | `https://<app>/sso/backchannel-logout` |

**ไม่บังคับ:** แถบ "เข้าสู่ระบบในชื่อ … · ไม่ใช่คุณ? เปลี่ยนบัญชี" (แสดงครั้งเดียวหลังเข้าแบบเงียบ) — ใส่ใน layout

```blade
@include('rus-sso::banner')
```

### ทำงานอย่างไร

| ระบบมี | สิ่งที่ package ทำ |
|---|---|
| route ชื่อ `login` (หน้า login ของตัวเอง) | เปิดแล้วถาม SSO แบบเงียบก่อน · ไม่ได้ login SSO = แสดงหน้า login เดิม (ถามซ้ำเมื่อพ้น 30 วินาที) |
| ไม่มี route `login` | middleware `auth` ส่งไปหน้า login ของ SSO |
| route ชื่อ `logout` (POST) | หลังระบบ logout ตามปกติ ส่งต่อไปออกจาก SSO และกลับมาปลายทางเดิม |
| middleware `auth` | ใช้ได้เหมือนเดิม (ไม่ต้องเปลี่ยนเป็น `sso.auth`) |

ปิดพฤติกรรมนี้ได้ด้วย `SSO_TAKEOVER=false` (แล้วใช้ `sso.auth` / `route('sso.logout')` เองแบบ v0.2)

ข้อมูลเฉพาะระบบตอน login (เช่น ดึงเลขบัตรจาก HR) ใช้ listener ของ `Rus\Sso\Events\SsoLoggedIn`

## Routes

| Method | Path | ชื่อ | หน้าที่ |
|---|---|---|---|
| GET | `/sso/login` | `sso.login` | เริ่ม login (`?fresh=1` บังคับใส่รหัสใหม่, `?silent=1` ถามแบบเงียบ) |
| GET | `/sso/callback` | `sso.callback` | รับ code จาก SSO |
| GET/POST | `/sso/logout` | `sso.logout` | logout ทั้งแอปและ SSO |
| POST | `/sso/switch` | `sso.switch` | เปลี่ยนบัญชี: ออกจาก SSO แล้วกรอกบัญชีใหม่ |
| POST | `/sso/backchannel-logout` | `sso.backchannel-logout` | SSO สั่ง logout (ไม่ผ่าน CSRF) |

เปลี่ยน prefix ได้ด้วย `SSO_ROUTE_PREFIX`

## อ่านข้อมูลผู้ใช้

```php
use Rus\Sso\Sso;

auth()->user();          // model User ของระบบ (ผูกด้วย SSO_MATCH_COLUMN หรือ users.sso_sub)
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

1. ติดตั้งตามขั้นตอนด้านบน — หน้า login เดิมยังใช้ได้ระหว่างเปลี่ยนผ่าน
2. เมื่อทุกคนเข้าผ่าน SSO ได้แล้ว ลบฟอร์มรหัสผ่าน / ลืมรหัสผ่านเดิมออก (Integration Spec หัวข้อ 3 ห้ามระบบรับรหัสผ่านเอง)
   ถ้าลบ route `login` ทิ้ง package จะสร้างให้ (ไปหน้า SSO)

## ออกเวอร์ชันใหม่

ใช้ semantic versioning ผ่าน git tag (`v0.1.0`, `v0.2.0`, …) ระบบที่ติดตั้งด้วย `^0.1` จะได้ patch / minor ใหม่เมื่อรัน `composer update rus/sso-laravel`

## เปลี่ยนจาก v0.2

- ต้องใช้ Laravel 12+ (ตามนโยบายมหาวิทยาลัย) และ `firebase/php-jwt` 7
- พฤติกรรมเดิมใช้ได้ทั้งหมด (`sso.auth`, `sso.role`, `sso_sub`) — ระบบที่ไม่มี route `login` / `logout` ของตัวเองไม่เห็นความต่าง
- ระบบที่มี route `login` / `logout` ของตัวเอง: จะถูกเชื่อมกับ SSO อัตโนมัติ (ปิดด้วย `SSO_TAKEOVER=false`)

```bash
composer require rus/sso-laravel:^0.3
```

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
