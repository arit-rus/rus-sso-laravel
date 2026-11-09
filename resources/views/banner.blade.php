{{--
    แถบ "เข้าสู่ระบบในชื่อ … · ไม่ใช่คุณ? เปลี่ยนบัญชี" — แสดงครั้งเดียวหลังเข้าระบบแบบเงียบผ่าน SSO
    ใส่ใน layout: @include('rus-sso::banner')   (ปรับหน้าตาได้: php artisan vendor:publish --tag=sso-views)
--}}
@if ($rusSsoBanner = session()->pull('sso.banner'))
<div role="status" style="display:flex;flex-wrap:wrap;align-items:center;gap:.25rem .5rem;margin:0 0 1rem;padding:.6rem 1rem;border-radius:.5rem;background:#eaf0fe;color:#1e3a8a;font-size:.9rem">
    <span>เข้าสู่ระบบในชื่อ <strong>{{ $rusSsoBanner['name'] }}</strong> ({{ $rusSsoBanner['username'] }})</span>
    <span>· ไม่ใช่คุณ?</span>
    <form method="POST" action="{{ route('sso.switch') }}" style="display:inline;margin:0">
        @csrf
        <button type="submit" style="background:none;border:0;padding:0;color:inherit;font:inherit;font-weight:600;text-decoration:underline;cursor:pointer">เปลี่ยนบัญชี</button>
    </form>
</div>
@endif
