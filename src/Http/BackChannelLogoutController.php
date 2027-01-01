<?php

namespace Pixalink\SocialitePixalink\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pixalink\SocialitePixalink\Oidc\InvalidTokenException;
use Pixalink\SocialitePixalink\Oidc\TokenValidator;
use Pixalink\SocialitePixalink\PixalinkSession;
use Pixalink\SocialitePixalink\PixalinkSessionEnded;

/**
 * OpenID Connect Back-Channel Logout 1.0 endpoint. It fires
 * PixalinkSessionEnded so the app ends that person's sessions its own way.
 */
class BackChannelLogoutController
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = $request->input('logout_token');

        try {
            if (! is_string($token) || $token === '') {
                throw new InvalidTokenException('No logout token.');
            }

            $claims = TokenValidator::fromConfig()->validateLogoutToken($token);

            $ttl = (int) config('pixalink-session.oidc.jti_ttl', 3600);

            if (! Cache::add('pixalink-oidc:jti:'.sha1($claims['jti']), true, $ttl)) {
                throw new InvalidTokenException('Logout token was used before.');
            }
        } catch (InvalidTokenException) {
            return $this->respond(['error' => 'invalid_request'], 400);
        }

        // Markers outlive the longest sign-in, so EnsurePixalinkSession ends matching sessions.
        $markerTtl = max($ttl, (int) config('pixalink-session.max_age', 43200));

        if (isset($claims['sid'])) {
            Cache::put('pixalink-oidc:sid:'.sha1($claims['sid']), $claims['jti'], $markerTtl);
        }

        if (isset($claims['sub'])) {
            Cache::put('pixalink-oidc:sub:'.sha1($claims['sub']), time(), $markerTtl);
        }

        event(new PixalinkSessionEnded(
            PixalinkSessionEnded::BACK_CHANNEL_LOGOUT,
            PixalinkSession::guard(),
            null,
            $claims['sub'] ?? null,
            $claims['sid'] ?? null,
        ));

        return $this->respond([], 200);
    }

    private function respond(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
