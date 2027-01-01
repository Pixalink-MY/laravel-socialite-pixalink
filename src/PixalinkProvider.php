<?php

namespace Pixalink\SocialitePixalink;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Str;
use Pixalink\SocialitePixalink\Oidc\InvalidTokenException;
use Pixalink\SocialitePixalink\Oidc\TokenValidator;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

class PixalinkProvider extends AbstractProvider
{
    public const IDENTIFIER = 'pixalink';

    /** Session key of the nonce sent with the authorize request. */
    public const NONCE_KEY = 'pixalink_oidc_nonce';

    /** @var array<string, mixed>|null Claims of the verified ID token. */
    private ?array $idTokenClaims = null;

    private function oidc(): bool
    {
        return (bool) config('pixalink-session.oidc.enabled', false);
    }

    protected function usesPKCE()
    {
        return $this->usesPKCE || ($this->oidc() && config('pixalink-session.oidc.pkce', false));
    }

    public function getScopes()
    {
        return $this->oidc() ? array_values(array_unique(array_merge(['openid', 'email', 'profile'], $this->scopes))) : $this->scopes;
    }

    protected function formatScopes(array $scopes, $scopeSeparator)
    {
        return parent::formatScopes($scopes, $this->oidc() ? ' ' : $scopeSeparator);
    }

    protected function getCodeFields($state = null)
    {
        $fields = parent::getCodeFields($state);

        if ($this->oidc()) {
            $nonce = Str::random(40);
            $this->request->session()->put(self::NONCE_KEY, $nonce);
            $fields['nonce'] = $nonce;
        }

        return $fields;
    }

    /**
     * With OIDC on, the ID token in the token response must pass every check
     * before the sign-in goes on.
     *
     * @throws InvalidTokenException
     */
    public function getAccessTokenResponse($code)
    {
        $response = parent::getAccessTokenResponse($code);

        if ($this->oidc()) {
            $nonce = $this->request->session()->pull(self::NONCE_KEY);
            $idToken = $response['id_token'] ?? null;

            if (! is_string($idToken) || $idToken === '') {
                throw new InvalidTokenException('Token response has no ID token.');
            }

            $this->idTokenClaims = TokenValidator::fromConfig()->validateIdToken($idToken, is_string($nonce) ? $nonce : null);
        }

        return $response;
    }

    protected function getBaseUrl(): string
    {
        return rtrim($this->getConfig('base_url', 'https://pixalink.io'), '/');
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase("{$this->getBaseUrl()}/oauth/authorize", $state);
    }

    protected function getTokenUrl(): string
    {
        return "{$this->getBaseUrl()}/oauth/token";
    }

    /**
     * @return array<string, mixed>
     */
    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get("{$this->getBaseUrl()}/api/user", [
            RequestOptions::HEADERS => [
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
            ],
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    protected function mapUserToObject(array $user): User
    {
        if ($this->idTokenClaims !== null && (string) $this->idTokenClaims['sub'] !== (string) ($user['id'] ?? '')) {
            throw new InvalidTokenException('ID token subject does not match the signed-in user.');
        }

        if (is_string($sid = $this->idTokenClaims['sid'] ?? null)) {
            $user['oidc_sid'] = $sid;
        }

        return (new User)->setRaw($user)->map([
            'id'              => $user['id'],
            'name'            => $user['name'],
            'email'           => $user['email'],
            'organisation_id' => $user['organisation_id'] ?? null,
        ]);
    }

    /**
     * @return string[]
     */
    public static function additionalConfigKeys(): array
    {
        return ['base_url'];
    }
}
