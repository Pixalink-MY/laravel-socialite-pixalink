<?php

namespace Pixalink\SocialitePixalink;

use GuzzleHttp\RequestOptions;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

class PixalinkProvider extends AbstractProvider
{
    public const IDENTIFIER = 'pixalink';

    protected function getBaseUrl(): string
    {
        return rtrim($this->getConfig('base_url', 'https://explore-uat.pixalink.io'), '/');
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
        return (new User)->setRaw($user)->map([
            'id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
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
