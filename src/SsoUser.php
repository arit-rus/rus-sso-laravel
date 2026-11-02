<?php

namespace Rus\Sso;

/** ข้อมูลผู้ใช้จาก claim มาตรฐาน (Integration Spec หัวข้อ 4.1) */
final class SsoUser
{
    public function __construct(
        public readonly string $sub,
        public readonly ?string $username,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly ?string $personId,
        public readonly ?string $userType,
        public readonly ?string $orgUnit,
        public readonly ?string $orgCode,
        /** @var string[] */
        public readonly array $roles,
        public readonly array $claims,
        /** วิธีเข้าสู่ระบบครั้งนี้: password | thaid | google | line */
        public readonly string $loginMethod = 'password',
    ) {}

    public static function fromClaims(array $claims): self
    {
        return new self(
            sub: (string) $claims['sub'],
            username: $claims['preferred_username'] ?? null,
            name: $claims['name'] ?? null,
            email: $claims['email'] ?? null,
            personId: $claims['person_id'] ?? null,
            userType: $claims['user_type'] ?? null,
            orgUnit: $claims['org_unit'] ?? null,
            orgCode: $claims['org_code'] ?? null,
            roles: array_values(array_unique(array_map('strval', (array) ($claims['roles'] ?? [])))),
            claims: $claims,
            loginMethod: (string) ($claims['login_method'] ?? 'password'),
        );
    }

    public function hasRole(string ...$roles): bool
    {
        return array_intersect($roles, $this->roles) !== [];
    }

    /** บุคคลภายนอก (login ด้วย ThaiD / LINE โดยไม่มีบัญชีมหาวิทยาลัย) */
    public function isGuest(): bool
    {
        return $this->userType === 'guest' || in_array('guest', $this->roles, true);
    }

    public function claim(string $key, mixed $default = null): mixed
    {
        return $this->claims[$key] ?? $default;
    }

    public function toArray(): array
    {
        return [
            'sub' => $this->sub,
            'username' => $this->username,
            'name' => $this->name,
            'email' => $this->email,
            'person_id' => $this->personId,
            'user_type' => $this->userType,
            'org_unit' => $this->orgUnit,
            'org_code' => $this->orgCode,
            'roles' => $this->roles,
            'login_method' => $this->loginMethod,
        ];
    }
}
