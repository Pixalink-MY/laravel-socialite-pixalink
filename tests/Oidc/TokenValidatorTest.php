<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Pixalink\SocialitePixalink\Oidc\InvalidTokenException;
use Pixalink\SocialitePixalink\Oidc\TokenValidator;

class TokenValidatorTest extends OidcTestCase
{
    private function validator(): TokenValidator
    {
        return TokenValidator::fromConfig();
    }

    public function test_valid_id_token_passes(): void
    {
        $claims = $this->validator()->validateIdToken($this->jwt($this->idClaims()), 'nonce-1');

        $this->assertSame('100', $claims['sub']);
    }

    public static function badIdClaims(): array
    {
        return [
            'wrong issuer' => [['iss' => 'https://evil.test']],
            'wrong audience' => [['aud' => 'other-client']],
            'audience list without client' => [['aud' => ['a', 'b']]],
            'expired' => [['exp' => time() - 600]],
            'issued in the future' => [['iat' => time() + 600]],
            'wrong nonce' => [['nonce' => 'other']],
            'no nonce' => [['nonce' => null]],
            'no exp' => [['exp' => null]],
            'no iat' => [['iat' => null]],
        ];
    }

    #[DataProvider('badIdClaims')]
    public function test_bad_id_token_is_refused(array $overrides): void
    {
        $claims = array_filter($this->idClaims($overrides), fn ($v) => $v !== null);

        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateIdToken($this->jwt($claims), 'nonce-1');
    }

    public function test_audience_list_with_client_passes(): void
    {
        $claims = $this->validator()->validateIdToken($this->jwt($this->idClaims(['aud' => ['x', self::CLIENT]])), 'nonce-1');

        $this->assertSame('100', $claims['sub']);
    }

    public function test_small_clock_skew_is_tolerated(): void
    {
        $token = $this->jwt($this->idClaims(['exp' => time() - 10, 'iat' => time() + 10]));

        $this->assertSame('100', $this->validator()->validateIdToken($token, 'nonce-1')['sub']);
    }

    public function test_missing_expected_nonce_is_refused(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateIdToken($this->jwt($this->idClaims()), null);
    }

    public function test_wrong_signature_is_refused(): void
    {
        [$otherKey] = $this->makeKey('kid-1');

        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateIdToken($this->jwt($this->idClaims(), $otherKey), 'nonce-1');
    }

    public function test_hs256_token_is_refused(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateIdToken($this->jwt($this->idClaims(), str_repeat('s', 32), 'kid-1', 'HS256'), 'nonce-1');
    }

    public function test_alg_none_is_refused(): void
    {
        $b64 = fn (array $v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');
        $token = $b64(['alg' => 'none', 'kid' => 'kid-1']).'.'.$b64($this->idClaims()).'.';

        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateIdToken($token, 'nonce-1');
    }

    public function test_unknown_kid_refetches_keys_once_and_accepts_rotated_key(): void
    {
        $this->validator()->validateIdToken($this->jwt($this->idClaims()), 'nonce-1');

        [$newKey, $newJwk] = $this->makeKey('kid-2');
        $this->fakeIssuer([$this->jwk, $newJwk]);

        $token = $this->jwt($this->idClaims(), $newKey, 'kid-2');
        $this->assertSame('100', $this->validator()->validateIdToken($token, 'nonce-1')['sub']);
    }

    public function test_unknown_kid_that_stays_unknown_refetches_only_once(): void
    {
        $this->validator()->validateIdToken($this->jwt($this->idClaims()), 'nonce-1');
        Http::assertSentCount(2);

        try {
            $this->validator()->validateIdToken($this->jwt($this->idClaims(), null, 'missing'), 'nonce-1');
            $this->fail('Unknown kid accepted.');
        } catch (InvalidTokenException) {
        }

        // One refetch of discovery and one of the key set.
        Http::assertSentCount(4);
    }

    public function test_keys_are_cached_between_validations(): void
    {
        $this->validator()->validateIdToken($this->jwt($this->idClaims()), 'nonce-1');
        $this->validator()->validateIdToken($this->jwt($this->idClaims()), 'nonce-1');

        Http::assertSentCount(2);
    }

    public function test_discovery_for_another_issuer_is_refused(): void
    {
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response(['issuer' => 'https://evil.test', 'jwks_uri' => 'https://evil.test/jwks']),
        ]);
        $this->app['cache']->flush();

        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateIdToken($this->jwt($this->idClaims()), 'nonce-1');
    }

    public function test_valid_logout_token_passes(): void
    {
        $claims = $this->validator()->validateLogoutToken($this->jwt($this->logoutClaims()));

        $this->assertSame('100', $claims['sub']);
    }

    public static function badLogoutClaims(): array
    {
        return [
            'wrong issuer' => [['iss' => 'https://evil.test']],
            'wrong audience' => [['aud' => 'other']],
            'no jti' => [['jti' => null]],
            'no events' => [['events' => null]],
            'wrong event' => [['events' => ['http://example.test/other' => new \stdClass]]],
            'nonce present' => [['nonce' => 'x']],
            'no iat' => [['iat' => null]],
            'old iat' => [['iat' => time() - 3600]],
            'no sub and no sid' => [['sub' => null, 'sid' => null]],
        ];
    }

    #[DataProvider('badLogoutClaims')]
    public function test_bad_logout_token_is_refused(array $overrides): void
    {
        $claims = array_filter($this->logoutClaims($overrides), fn ($v) => $v !== null);

        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateLogoutToken($this->jwt($claims));
    }

    public function test_logout_token_with_wrong_signature_is_refused(): void
    {
        [$otherKey] = $this->makeKey('kid-1');

        $this->expectException(InvalidTokenException::class);
        $this->validator()->validateLogoutToken($this->jwt($this->logoutClaims(), $otherKey));
    }
}
