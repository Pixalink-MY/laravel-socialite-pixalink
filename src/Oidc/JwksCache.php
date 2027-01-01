<?php

namespace Pixalink\SocialitePixalink\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fetches the discovery document and the signing keys it points to, and
 * caches both for a while.
 */
class JwksCache
{
    public function __construct(
        private readonly string $issuer,
        private readonly int $ttl = 3600,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function discovery(): array
    {
        return Cache::remember($this->cacheKey('discovery'), $this->ttl, function () {
            $document = $this->fetch(rtrim($this->issuer, '/').'/.well-known/openid-configuration');

            if (($document['issuer'] ?? null) !== $this->issuer || ! is_string($document['jwks_uri'] ?? null)) {
                throw new InvalidTokenException('Discovery document is not valid for this issuer.');
            }

            return $document;
        });
    }

    /**
     * The signing key with the given id. An id that is not cached triggers
     * one refetch of the key set, so a rotated key works at once.
     */
    public function key(string $kid): Key
    {
        $key = $this->find($this->keys(false), $kid);

        if ($key === null) {
            $key = $this->find($this->keys(true), $kid);
        }

        return $key ?? throw new InvalidTokenException('Signing key not found.');
    }

    /**
     * @param  array<string, mixed>  $jwks
     */
    private function find(array $jwks, string $kid): ?Key
    {
        foreach ($jwks['keys'] ?? [] as $jwk) {
            if (($jwk['kid'] ?? null) === $kid && ($jwk['kty'] ?? null) === 'RSA') {
                try {
                    return JWK::parseKey($jwk, 'RS256');
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function keys(bool $refresh): array
    {
        $key = $this->cacheKey('jwks');

        if (! $refresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        if ($refresh) {
            Cache::forget($this->cacheKey('discovery'));
        }

        $jwks = $this->fetch($this->discovery()['jwks_uri']);
        Cache::put($key, $jwks, $this->ttl);

        return $jwks;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $url): array
    {
        try {
            $data = Http::acceptJson()->timeout(5)->get($url)->throw()->json();
        } catch (Throwable) {
            throw new InvalidTokenException('Could not fetch OpenID Connect metadata.');
        }

        return is_array($data) ? $data : throw new InvalidTokenException('OpenID Connect metadata is not valid.');
    }

    private function cacheKey(string $name): string
    {
        return 'pixalink-oidc:'.$name.':'.sha1($this->issuer);
    }
}
