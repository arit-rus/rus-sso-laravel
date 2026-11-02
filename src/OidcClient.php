<?php

namespace Rus\Sso;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Http;
use Rus\Sso\Exceptions\SsoException;
use Throwable;

/**
 * OpenID Connect client ตาม Integration Spec v1.0
 * (Authorization Code + PKCE, ตรวจ token ด้วย JWKS, back-channel logout)
 */
class OidcClient
{
    public const BACKCHANNEL_LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    public function __construct(
        protected array $config,
        protected Cache $cache,
    ) {
        if (empty($config['issuer']) || empty($config['client_id'])) {
            throw new SsoException('ยังไม่ได้ตั้งค่า SSO_ISSUER / SSO_CLIENT_ID');
        }
    }

    public function discovery(): array
    {
        return $this->cache->remember($this->cacheKey('discovery'), $this->config['cache_ttl'], function () {
            $response = Http::timeout($this->config['http_timeout'])
                ->acceptJson()
                ->get($this->config['issuer'].'/.well-known/openid-configuration');

            if (! $response->successful()) {
                throw new SsoException('อ่าน discovery ของ SSO ไม่สำเร็จ (HTTP '.$response->status().')');
            }

            return $response->json();
        });
    }

    public function authorizationUrl(string $state, string $nonce, string $codeVerifier, string $redirectUri, array $extra = []): string
    {
        $query = array_merge([
            'response_type' => 'code',
            'client_id' => $this->config['client_id'],
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $this->config['scopes']),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::codeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ], $extra);

        return $this->discovery()['authorization_endpoint'].'?'.http_build_query($query);
    }

    public function exchangeCode(string $code, string $codeVerifier, string $redirectUri): array
    {
        $request = Http::timeout($this->config['http_timeout'])->asForm()->acceptJson();

        if (! empty($this->config['client_secret'])) {
            $request = $request->withBasicAuth($this->config['client_id'], $this->config['client_secret']);
        }

        $response = $request->post($this->discovery()['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $this->config['client_id'],
            'code_verifier' => $codeVerifier,
        ]);

        if (! $response->successful() || ! $response->json('id_token')) {
            throw new SsoException('แลก authorization code ไม่สำเร็จ: '.($response->json('error_description') ?? $response->json('error') ?? $response->status()));
        }

        return $response->json();
    }

    /** ตรวจ ID Token ตามหัวข้อ 5 แล้วคืน claims */
    public function verifyIdToken(string $idToken, string $expectedNonce): array
    {
        $claims = $this->decode($idToken);

        if (! hash_equals($expectedNonce, (string) ($claims['nonce'] ?? ''))) {
            throw new SsoException('nonce ใน ID Token ไม่ตรงกัน');
        }

        return $claims;
    }

    /** ตรวจ logout_token ตาม OpenID Connect Back-Channel Logout 1.0 หัวข้อ 2.6 */
    public function verifyLogoutToken(string $logoutToken): array
    {
        $claims = $this->decode($logoutToken);

        if (! is_array($claims['events'] ?? null) || ! array_key_exists(self::BACKCHANNEL_LOGOUT_EVENT, $claims['events'])) {
            throw new SsoException('logout_token ไม่มี event back-channel logout');
        }

        if (array_key_exists('nonce', $claims)) {
            throw new SsoException('logout_token ต้องไม่มี nonce');
        }

        if (empty($claims['sid']) && empty($claims['sub'])) {
            throw new SsoException('logout_token ต้องมี sid หรือ sub');
        }

        return $claims;
    }

    public function endSessionUrl(?string $idTokenHint, ?string $postLogoutRedirectUri): ?string
    {
        $endpoint = $this->discovery()['end_session_endpoint'] ?? null;

        if (! $endpoint) {
            return null;
        }

        return $endpoint.'?'.http_build_query(array_filter([
            'client_id' => $this->config['client_id'],
            'id_token_hint' => $idTokenHint,
            'post_logout_redirect_uri' => $postLogoutRedirectUri,
        ]));
    }

    /** ตรวจลายเซ็น (RS256 เท่านั้น), iss, aud, exp แล้วคืน claims */
    public function decode(string $jwt): array
    {
        JWT::$leeway = $this->config['leeway'];

        try {
            $payload = JWT::decode($jwt, $this->keys());
        } catch (\UnexpectedValueException $e) {
            // อาจเป็นกุญแจใหม่ที่ยังไม่อยู่ใน cache (การหมุนกุญแจ) — โหลด JWKS ใหม่หนึ่งครั้ง
            if (! str_contains($e->getMessage(), '"kid"')) {
                throw new SsoException('token ไม่ถูกต้อง: '.$e->getMessage(), previous: $e);
            }
            try {
                $payload = JWT::decode($jwt, $this->keys(refresh: true));
            } catch (Throwable $e) {
                throw new SsoException('token ไม่ถูกต้อง: '.$e->getMessage(), previous: $e);
            }
        } catch (Throwable $e) {
            throw new SsoException('token ไม่ถูกต้อง: '.$e->getMessage(), previous: $e);
        }

        $claims = json_decode(json_encode($payload), true);

        if (($claims['iss'] ?? null) !== $this->config['issuer']) {
            throw new SsoException('issuer ของ token ไม่ถูกต้อง');
        }

        $audience = (array) ($claims['aud'] ?? []);
        if (! in_array($this->config['client_id'], $audience, true)) {
            throw new SsoException('audience ของ token ไม่ใช่ระบบนี้');
        }

        if (count($audience) > 1 && isset($claims['azp']) && $claims['azp'] !== $this->config['client_id']) {
            throw new SsoException('azp ของ token ไม่ใช่ระบบนี้');
        }

        return $claims;
    }

    /** @return array<string, \Firebase\JWT\Key> */
    protected function keys(bool $refresh = false): array
    {
        $key = $this->cacheKey('jwks');

        if ($refresh) {
            $this->cache->forget($key);
        }

        $jwks = $this->cache->remember($key, $this->config['cache_ttl'], function () {
            $response = Http::timeout($this->config['http_timeout'])->acceptJson()->get($this->discovery()['jwks_uri']);

            if (! $response->successful()) {
                throw new SsoException('อ่าน JWKS ของ SSO ไม่สำเร็จ');
            }

            return $response->json();
        });

        // ใช้เฉพาะกุญแจสำหรับลงนาม และบังคับ RS256 (ห้าม none / HS256)
        $jwks['keys'] = array_values(array_filter($jwks['keys'] ?? [], fn ($k) => ($k['use'] ?? 'sig') === 'sig' && ($k['kty'] ?? '') === 'RSA'));

        return JWK::parseKeySet($jwks, 'RS256');
    }

    protected function cacheKey(string $name): string
    {
        return 'rus-sso:'.$name.':'.sha1($this->config['issuer']);
    }

    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
