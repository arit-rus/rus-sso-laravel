<?php

namespace Rus\Sso\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Rus\Sso\SsoUser;

class SsoLoggedIn
{
    public function __construct(
        public readonly Authenticatable $user,
        public readonly SsoUser $ssoUser,
    ) {}
}
