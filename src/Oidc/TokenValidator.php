<?php

namespace Pixalink\SocialitePixalink\Oidc;

use Firebase\JWT\JWT;
use Throwable;

/**
 * Checks ID tokens and logout tokens: RS256 signature against the issuer's
 * keys, issuer, audience, expiry and issued-at time.
 */
class TokenValidator
{
    public const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    public function __construct(
        private readonly JwksCache $keys,
        private readonly string $issuer,
        private readonly string $clientId,
        private readonly int $leeway = 30,
        private readonly int $logoutMaxAge = 300,
    ) {}

    public static function fromConfig(): self
    {
        $issuer = rtrim((string) (config('pixalink-session.oidc.issuer') ?: config('services.pixalink.base_url', 'https://pixalink.io')), '/');

        return new self(
            new JwksCache($issuer, (int) config('pixalink-session.oidc.jwks_ttl', 3600)),
            $issuer,
            (string) config('services.pixalink.client_id'),
            (int) config('pixalink-session.oidc.leeway', 30),
            (int) config('pixalink-session.oidc.logout_max_age', 300),
        );
    }

    public function discovery(): JwksCache
    {
        return $this->keys;
    }

    /**
     * @return array<string, mixed> The claims.
     */
    public function validateIdToken(string $jwt, ?string $expectedNonce): array
    {
        $claims = $this->verify($jwt);

        foreach (['exp', 'iat', 'sub'] as $claim) {
            if (! isset($claims[$claim])) {
                throw new InvalidTokenException("ID token has no {$claim} claim.");
            }
        }

        if ($expectedNonce === null || $expectedNonce === ''
            || ! is_string($claims['nonce'] ?? null)
            || ! hash_equals($expectedNonce, $claims['nonce'])) {
            throw new InvalidTokenException('ID token nonce does not match.');
        }

        return $claims;
    }

    /**
     * @return array<string, mixed> The claims.
     */
    public function validateLogoutToken(string $jwt): array
    {
        $claims = $this->verify($jwt);

        if (! is_int($claims['iat'] ?? null) || abs(time() - $claims['iat']) > $this->logoutMaxAge) {
            throw new InvalidTokenException('Logout token issued-at time is not acceptable.');
        }

        if (! is_string($claims['jti'] ?? null) || $claims['jti'] === '') {
            throw new InvalidTokenException('Logout token has no jti claim.');
        }

        if (! isset($claims['events'][self::LOGOUT_EVENT]) || ! is_array($claims['events'][self::LOGOUT_EVENT])) {
            throw new InvalidTokenException('Logout token has no logout event.');
        }

        if (array_key_exists('nonce', $claims)) {
            throw new InvalidTokenException('Logout token must not have a nonce.');
        }

        $hasSub = is_string($claims['sub'] ?? null) && $claims['sub'] !== '';
        $hasSid = is_string($claims['sid'] ?? null) && $claims['sid'] !== '';

        if (! $hasSub && ! $hasSid) {
            throw new InvalidTokenException('Logout token has neither sub nor sid.');
        }

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    private function verify(string $jwt): array
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            throw new InvalidTokenException('Token is not a JWT.');
        }

        $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true);

        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            throw new InvalidTokenException('Token header is not acceptable.');
        }

        $key = $this->keys->key($header['kid']);

        $previous = JWT::$leeway;
        JWT::$leeway = $this->leeway;

        try {
            $claims = (array) JWT::decode($jwt, $key);
        } catch (Throwable $e) {
            throw new InvalidTokenException('Token signature or time check failed.', 0, $e);
        } finally {
            JWT::$leeway = $previous;
        }

        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new InvalidTokenException('Token issuer does not match.');
        }

        $aud = $claims['aud'] ?? null;

        if ($this->clientId === '' || ! in_array($this->clientId, (array) $aud, true)) {
            throw new InvalidTokenException('Token audience does not match.');
        }

        return json_decode(json_encode($claims), true);
    }
}
