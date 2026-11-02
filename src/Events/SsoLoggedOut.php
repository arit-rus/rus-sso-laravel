<?php

namespace Rus\Sso\Events;

class SsoLoggedOut
{
    /**
     * @param  string  $via  'user' (ผู้ใช้กด logout) หรือ 'backchannel' (SSO สั่ง)
     * @param  string[]  $sessionIds  session ของแอปที่ถูกลบ
     */
    public function __construct(
        public readonly ?string $sub,
        public readonly ?string $sid,
        public readonly string $via,
        public readonly array $sessionIds = [],
    ) {}
}
