<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Pixalink\SocialitePixalink\Tests\TestCase;

abstract class OidcTestCase extends TestCase
{
    public const ISSUER = 'https://pixalink.test';

    public const CLIENT = 'client-1';

    protected string $privateKey;

    protected array $jwk;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->privateKey, $this->jwk] = $this->makeKey('kid-1');
        $this->fakeIssuer([$this->jwk]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('services.pixalink.client_id', self::CLIENT);
        $app['config']->set('pixalink-session.oidc.enabled', true);
        $app['config']->set('pixalink-session.oidc.backchannel_logout', true);
    }

    /**
     * @return array{0: string, 1: array<string, string>} Private key PEM and public JWK.
     */
    protected function makeKey(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        $b64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        return [$pem, [
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid,
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ]];
    }

    protected function fakeIssuer(array $keys): void
    {
        Http::clearResolvedInstance(Factory::class);
        $this->app->forgetInstance(Factory::class);
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'jwks_uri' => self::ISSUER.'/oauth/jwks',
            ]),
            self::ISSUER.'/oauth/jwks' => Http::response(['keys' => $keys]),
        ]);
    }

    protected function jwt(array $claims, ?string $key = null, string $kid = 'kid-1', string $alg = 'RS256'): string
    {
        return JWT::encode($claims, $key ?? $this->privateKey, $alg, $kid);
    }

    protected function idClaims(array $overrides = []): array
    {
        return array_merge([
            'iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => '100',
            'iat' => time(), 'exp' => time() + 300, 'nonce' => 'nonce-1',
        ], $overrides);
    }

    protected function logoutClaims(array $overrides = []): array
    {
        return array_merge([
            'iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => '100', 'sid' => 'sid-1',
            'iat' => time(), 'jti' => bin2hex(random_bytes(8)),
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass],
        ], $overrides);
    }
}
