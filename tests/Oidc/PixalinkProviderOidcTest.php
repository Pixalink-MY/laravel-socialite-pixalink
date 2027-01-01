<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Pixalink\SocialitePixalink\Oidc\InvalidTokenException;
use Pixalink\SocialitePixalink\PixalinkProvider;
use SocialiteProviders\Manager\Config;

class PixalinkProviderOidcTest extends OidcTestCase
{
    private function provider(Request $request, array $responses = []): PixalinkProvider
    {
        return (new PixalinkProvider($request, 'client-1', 'secret', 'https://app.test/cb'))
            ->setConfig(new Config('client-1', 'secret', 'https://app.test/cb', ['base_url' => self::ISSUER]))
            ->setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler($responses))]));
    }

    private function request(array $query = []): Request
    {
        $request = Request::create('/cb', 'GET', $query);
        $request->setLaravelSession(new Store('t', new ArraySessionHandler(10)));

        return $request;
    }

    private function authorizeQuery(Request $request): array
    {
        $url = $this->provider($request)->redirect()->getTargetUrl();
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function signInWith(string $idToken, ?string $nonce = 'nonce-1'): \Laravel\Socialite\Two\User
    {
        $request = $this->request(['state' => 'st', 'code' => 'c']);
        $request->session()->put('state', 'st');
        if ($nonce !== null) {
            $request->session()->put(PixalinkProvider::NONCE_KEY, $nonce);
        }

        return $this->provider($request, [
            new Response(200, [], json_encode(['access_token' => 'at', 'id_token' => $idToken])),
            new Response(200, [], json_encode(['id' => 100, 'name' => 'A', 'email' => 'a@example.com'])),
        ])->user();
    }

    public function test_authorize_request_has_scopes_and_nonce_stored_in_session(): void
    {
        $request = $this->request();
        $query = $this->authorizeQuery($request);

        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame($request->session()->get(PixalinkProvider::NONCE_KEY), $query['nonce']);
        $this->assertGreaterThanOrEqual(32, strlen($query['nonce']));
        $this->assertArrayNotHasKey('code_challenge', $query);
    }

    public function test_pkce_s256_when_flag_is_on(): void
    {
        $this->app['config']->set('pixalink-session.oidc.pkce', true);
        $request = $this->request();
        $query = $this->authorizeQuery($request);

        $verifier = $request->session()->get('code_verifier');
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $query['code_challenge']);
    }

    public function test_flags_off_keeps_current_authorize_request(): void
    {
        $this->app['config']->set('pixalink-session.oidc.enabled', false);
        $this->app['config']->set('pixalink-session.oidc.pkce', true);
        $request = $this->request();
        $query = $this->authorizeQuery($request);

        $this->assertArrayNotHasKey('nonce', $query);
        $this->assertArrayNotHasKey('code_challenge', $query);
        $this->assertSame('', $query['scope']);
        $this->assertNull($request->session()->get(PixalinkProvider::NONCE_KEY));
    }

    public function test_flags_off_sign_in_needs_no_id_token(): void
    {
        $this->app['config']->set('pixalink-session.oidc.enabled', false);
        $request = $this->request(['state' => 'st', 'code' => 'c']);
        $request->session()->put('state', 'st');

        $user = $this->provider($request, [
            new Response(200, [], json_encode(['access_token' => 'at'])),
            new Response(200, [], json_encode(['id' => 100, 'name' => 'A', 'email' => 'a@example.com'])),
        ])->user();

        $this->assertSame(100, $user->getId());
    }

    public function test_valid_id_token_signs_in(): void
    {
        $user = $this->signInWith($this->jwt($this->idClaims()));

        $this->assertSame(100, $user->getId());
        $this->assertSame('at', $user->token);
    }

    public function test_bad_id_tokens_are_refused(): void
    {
        [$otherKey] = $this->makeKey('kid-1');
        $cases = [
            'signature' => $this->jwt($this->idClaims(), $otherKey),
            'aud' => $this->jwt($this->idClaims(['aud' => 'other'])),
            'iss' => $this->jwt($this->idClaims(['iss' => 'https://evil.test'])),
            'expired' => $this->jwt($this->idClaims(['exp' => time() - 600])),
            'nonce' => $this->jwt($this->idClaims(['nonce' => 'other'])),
        ];

        foreach ($cases as $name => $token) {
            try {
                $this->signInWith($token);
                $this->fail("Accepted bad {$name}.");
            } catch (InvalidTokenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_missing_stored_nonce_is_refused(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->signInWith($this->jwt($this->idClaims()), null);
    }

    public function test_id_token_for_another_user_is_refused(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->signInWith($this->jwt($this->idClaims(['sub' => '999'])));
    }
}
