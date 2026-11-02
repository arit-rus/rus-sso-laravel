<?php

namespace Rus\Sso\Tests\Fixtures;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

/** จำลอง Keycloak: discovery, JWKS, token endpoint และการออก JWT ที่ลงนามจริง */
class FakeIdp
{
    public const ISSUER = 'https://sso.test/realms/university';

    public string $privateKey;
    public array $jwk;
    public string $kid = 'key-1';

    /** id_token ที่ token endpoint จะคืนในครั้งถัดไป */
    public ?string $nextIdToken = null;

    public array $tokenRequests = [];

    public function __construct()
    {
        [$this->privateKey, $this->jwk] = self::generateKey($this->kid);
    }

    public static function generateKey(string $kid): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $pem);
        $d = openssl_pkey_get_details($res)['rsa'];
        $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        return [$pem, ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($d['n']), 'e' => $b64($d['e'])]];
    }

    public function fake(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/.well-known/openid-configuration')) {
                return Http::response([
                    'issuer' => self::ISSUER,
                    'authorization_endpoint' => self::ISSUER.'/protocol/openid-connect/auth',
                    'token_endpoint' => self::ISSUER.'/protocol/openid-connect/token',
                    'jwks_uri' => self::ISSUER.'/protocol/openid-connect/certs',
                    'end_session_endpoint' => self::ISSUER.'/protocol/openid-connect/logout',
                ]);
            }

            if (str_ends_with($url, '/certs')) {
                return Http::response(['keys' => [$this->jwk]]);
            }

            if (str_ends_with($url, '/token')) {
                $this->tokenRequests[] = $request->data();

                return Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $this->nextIdToken]);
            }

            return Http::response('not found', 404);
        });
    }

    public function sign(array $claims, ?string $key = null, ?string $kid = null): string
    {
        return JWT::encode($claims, $key ?? $this->privateKey, 'RS256', $kid ?? $this->kid);
    }

    public function idToken(string $nonce, array $overrides = []): string
    {
        return $this->sign(array_merge([
            'iss' => self::ISSUER,
            'aud' => 'test-app',
            'azp' => 'test-app',
            'sub' => 'user-uuid-1',
            'sid' => 'sid-1',
            'nonce' => $nonce,
            'iat' => time(),
            'exp' => time() + 300,
            'preferred_username' => '6512345678',
            'name' => 'สมชาย ใจดี',
            'email' => 'somchai.j@rmutsb.ac.th',
            'person_id' => '6512345678',
            'user_type' => 'student',
            'org_unit' => 'คณะวิศวกรรมศาสตร์',
            'org_code' => 'ENG',
            'roles' => ['student'],
        ], $overrides));
    }

    public function logoutToken(array $overrides = []): string
    {
        return $this->sign(array_merge([
            'iss' => self::ISSUER,
            'aud' => 'test-app',
            'iat' => time(),
            'exp' => time() + 300,
            'jti' => bin2hex(random_bytes(8)),
            'sub' => 'user-uuid-1',
            'sid' => 'sid-1',
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass],
        ], $overrides));
    }
}
