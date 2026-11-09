<?php

return [

    /*
    | Issuer ของ SSO เช่น https://sso.rmutsb.ac.th/realms/university
    | ระบบอ่าน endpoint อื่นทั้งหมดจาก {issuer}/.well-known/openid-configuration
    */
    'issuer' => rtrim((string) env('SSO_ISSUER', ''), '/'),

    'client_id' => env('SSO_CLIENT_ID'),
    'client_secret' => env('SSO_CLIENT_SECRET'),

    // Integration Spec หัวข้อ 4
    'scopes' => ['openid', 'profile', 'email', 'university'],

    // ปลายทางหลัง login / logout (null = '/')
    'home' => env('SSO_HOME', '/'),
    'post_logout_redirect' => env('SSO_POST_LOGOUT_REDIRECT'),

    'route_prefix' => env('SSO_ROUTE_PREFIX', 'sso'),

    // guard ที่ใช้ login ผู้ใช้
    'guard' => env('SSO_GUARD', 'web'),

    /*
    | การผูกผู้ใช้ SSO กับตาราง users ของระบบ (Integration Spec หัวข้อ 4.2)
    | ใช้ resolver ของตัวเองได้โดย implement Rus\Sso\Contracts\UserResolver
    */
    'user_resolver' => Rus\Sso\Resolvers\EloquentUserResolver::class,
    'user_model' => env('SSO_USER_MODEL', 'App\\Models\\User'),
    'users_table' => 'users',

    /*
    | จับคู่ผู้ใช้ SSO กับตาราง users
    | ค่าเริ่มต้น: คอลัมน์ sso_sub (migration เพิ่มให้) เทียบกับ claim sub
    | ระบบที่มีผู้ใช้อยู่แล้ว: SSO_MATCH_COLUMN=username (คอลัมน์เดิมของระบบ) — เทียบกับ username ของ AD
    |   ไม่แก้ตาราง users เลย
    */
    'identifier_column' => env('SSO_MATCH_COLUMN', 'sso_sub'),
    // claim ที่ใช้เทียบ (null = sub ถ้าใช้ sso_sub, ไม่อย่างนั้น preferred_username)
    'identifier_claim' => env('SSO_MATCH_CLAIM'),

    // false = เข้าได้เฉพาะผู้ที่มีอยู่ในตาราง users แล้ว (ไม่สร้างใหม่)
    'create_users' => (bool) env('SSO_CREATE_USERS', true),

    // คอลัมน์ในตาราง users => claim ใน token (อัปเดตทุกครั้งที่ login)
    'attribute_map' => [
        'name' => 'name',
        'email' => 'email',
    ],

    // ผู้ใช้ไม่ได้มี role ใดเลยในรายการนี้ = ปฏิเสธการเข้าใช้ (ว่าง = ทุกคนเข้าได้)
    'allowed_roles' => [],

    /*
    | บุคคลภายนอก (user_type = guest) ที่ login ด้วย ThaiD / LINE โดยไม่มีบัญชีมหาวิทยาลัย
    | ปิดไว้เป็นค่าเริ่มต้น — เปิดเฉพาะระบบที่ให้บริการคนนอก เช่น ระบบรับสมัคร
    */
    'allow_guests' => (bool) env('SSO_ALLOW_GUESTS', false),

    /*
    | วิธีเข้าสู่ระบบที่ยอมรับ: password, thaid, google, line (null = ทุกวิธี)
    | เช่น ระบบการเงิน: ['password', 'thaid'] — ผู้ที่ login ด้วย LINE จะถูกขอให้เข้าสู่ระบบใหม่
    */
    'allowed_login_methods' => null,

    /*
    | ระบบที่มีหน้า login / logout ของตัวเอง (route ชื่อ login / logout) — ใช้ SSO ได้โดยไม่ต้องแก้โค้ด
    | - เปิดหน้า login: ถาม SSO แบบเงียบก่อน — login SSO อยู่แล้วเข้าได้ทันที ไม่อย่างนั้นแสดงหน้า login เดิม
    | - กด logout: ออกจาก SSO ด้วย
    | - ระบบที่ไม่มี route login: package สร้างให้ (ไปหน้า SSO) ทำให้ middleware auth เดิมใช้ได้ทันที
    */
    'takeover' => (bool) env('SSO_TAKEOVER', true),
    // ถาม SSO แบบเงียบซ้ำได้เมื่อพ้นกี่วินาที (กันวนเมื่อยังไม่ได้ login SSO)
    'silent_retry' => 30,

    // อายุ cache ของ discovery / JWKS (วินาที)
    'cache_ttl' => 3600,

    // ยอมให้เวลาเครื่องคลาดเคลื่อนได้ (Integration Spec หัวข้อ 5)
    'leeway' => 60,

    'http_timeout' => 10,
];
