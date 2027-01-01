<?php

namespace Pixalink\SocialitePixalink;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Ends a Pixalink sign-in in this app once Pixalink no longer confirms it.
 */
class EnsurePixalinkSession
{
    /** Seconds to wait before asking Pixalink again after a failed check. */
    private const RETRY_AFTER = 60;

    /**
     * Seconds during which other requests of the same session skip the check.
     * As long as the retry wait, so a request that saves an older copy of the
     * session cannot cause a second check before the next one is due anyway.
     */
    private const LOCK_SECONDS = self::RETRY_AFTER;

    private const CONNECT_TIMEOUT = 2;

    private const TIMEOUT = 3;

    /** Container key of the onlyFor() callback; the container is per app, so this keeps no static state. */
    private const ONLY_FOR = 'pixalink-session.only-for';

    private const CONFIRMED = 'confirmed';

    private const FAILED = 'failed';

    /**
     * Limits the check to the users for whom the callback returns true,
     * such as people who signed in with Pixalink. Call it in a service
     * provider's boot method.
     *
     * @param  (callable(\Illuminate\Contracts\Auth\Authenticatable): bool)|null  $callback
     */
    public static function onlyFor(?callable $callback): void
    {
        $callback === null
            ? app()->forgetInstance(self::ONLY_FOR)
            : app()->instance(self::ONLY_FOR, $callback);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $guardName = PixalinkSession::guard();
        $guard = Auth::guard($guardName);

        if ($this->isExcluded($request) || ! $guard->check() || ! $this->appliesTo($guard->user())) {
            return $next($request);
        }

        $session = $request->session();
        $record = $session->get(PixalinkSession::KEY);
        $token = $this->token($record);
        $cacheKey = 'pixalink-session:'.hash('sha256', $session->getId());

        // A request that ran alongside a sign-out may have saved the session again.
        if (is_string($ended = Cache::get("{$cacheKey}:ended"))) {
            return $this->signOut($request, $guard, $guardName, $ended, $record, $cacheKey);
        }

        if ($token === null) {
            return $this->signOut($request, $guard, $guardName, PixalinkSessionEnded::NO_RECORD, $record, $cacheKey);
        }

        $loggedOutAt = Cache::get('pixalink-oidc:sub:'.sha1((string) ($record['id'] ?? '')));

        if (is_int($loggedOutAt) && ($record['signed_in_at'] ?? 0) <= $loggedOutAt
            || is_string($record['sid'] ?? null) && Cache::has('pixalink-oidc:sid:'.sha1($record['sid']))) {
            return $this->signOut($request, $guard, $guardName, PixalinkSessionEnded::BACK_CHANNEL_LOGOUT, $record, $cacheKey);
        }

        if (PixalinkSession::text($record['user']) !== PixalinkSession::text($guard->id())) {
            return $this->signOut($request, $guard, $guardName, PixalinkSessionEnded::OTHER_ACCOUNT, $record, $cacheKey);
        }

        $now = now()->getTimestamp();

        if ($now - $record['signed_in_at'] > (int) config('pixalink-session.max_age', 43200)) {
            return $this->signOut($request, $guard, $guardName, PixalinkSessionEnded::TOO_OLD, $record, $cacheKey);
        }

        if ($now - $record['checked_at'] <= (int) config('pixalink-session.check_interval', 300)
            || ($record['retry_at'] ?? 0) > $now
            || ! Cache::lock($cacheKey, self::LOCK_SECONDS)->get()) {
            return $next($request);
        }

        $answer = $this->ask($token, $record);

        if ($answer === self::CONFIRMED) {
            $session->put(PixalinkSession::KEY, ['checked_at' => $now, 'retry_at' => null] + $record);

            return $next($request);
        }

        if ($answer !== self::FAILED) {
            return $this->signOut($request, $guard, $guardName, $answer, $record, $cacheKey);
        }

        if ($now - $record['checked_at'] > (int) config('pixalink-session.grace', 3600)) {
            return $this->signOut($request, $guard, $guardName, PixalinkSessionEnded::UNREACHABLE, $record, $cacheKey);
        }

        $session->put(PixalinkSession::KEY, ['retry_at' => $now + self::RETRY_AFTER] + $record);

        return $next($request);
    }

    /**
     * The decrypted access token of a complete record, or null.
     */
    private function token(mixed $record): ?string
    {
        if (! is_array($record)
            || ! is_string($record['id'] ?? null)
            || ! is_string($record['token'] ?? null)
            || ! is_int($record['signed_in_at'] ?? null)
            || ! is_int($record['checked_at'] ?? null)
            || ! array_key_exists('organisation_id', $record)
            || ! array_key_exists('user', $record)) {
            return null;
        }

        try {
            return Crypt::decryptString($record['token']);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Asks Pixalink whether the token still belongs to the same person.
     * Returns CONFIRMED, FAILED (no usable answer) or a sign-out reason.
     */
    private function ask(string $token, array $record): string
    {
        try {
            $baseUrl = rtrim(config('services.pixalink.base_url') ?: 'https://pixalink.io', '/');
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->acceptJson()
                ->withToken($token)
                ->get("{$baseUrl}/api/user");

            if (in_array($response->status(), [401, 403], true)) {
                return PixalinkSessionEnded::REFUSED;
            }

            $user = $response->status() === 200 ? $response->json() : null;
        } catch (Throwable) {
            return self::FAILED;
        }

        if (! is_array($user)
            || ! is_scalar($user['id'] ?? null)
            || ! array_key_exists('organisation_id', $user)
            || ! (is_scalar($user['organisation_id']) || $user['organisation_id'] === null)) {
            return self::FAILED;
        }

        if (PixalinkSession::text($user['id']) !== $record['id']
            || PixalinkSession::text($user['organisation_id']) !== $record['organisation_id']) {
            return PixalinkSessionEnded::OTHER_ACCOUNT;
        }

        if (($user['deleted_at'] ?? null) !== null || ! empty($user['is_service_account'])) {
            return PixalinkSessionEnded::REFUSED;
        }

        return self::CONFIRMED;
    }

    private function signOut(Request $request, Guard $guard, string $guardName, string $reason, mixed $record, string $cacheKey): Response
    {
        event(new PixalinkSessionEnded(
            $reason,
            $guardName,
            $guard->id(),
            is_array($record) && is_string($record['id'] ?? null) ? $record['id'] : null,
        ));

        Cache::put("{$cacheKey}:ended", $reason, self::LOCK_SECONDS);

        if ($guard instanceof SessionGuard) {
            // A remember cookie may have been copied: make it worthless everywhere,
            // including routes without this middleware. Other devices signed in
            // with that cookie have no record and would be signed out anyway.
            if ($guard->viaRemember() && ($user = $guard->user()) !== null) {
                $guard->getProvider()->updateRememberToken($user, Str::random(60));
            }

            $recaller = $guard->getRecallerName();
            $guard->logoutCurrentDevice();
            Cookie::queue(Cookie::forget($recaller));
        } elseif ($guard instanceof StatefulGuard) {
            $guard->logout();
        }

        $session = $request->session();
        $session->invalidate();
        $session->regenerateToken();

        if ($request->hasHeader('X-Livewire') || $request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($request->isMethod('GET') && $this->isOwnHost($request)) {
            $session->put('url.intended', $request->fullUrl());
        }

        $signIn = (string) config('pixalink-session.sign_in_route', 'login');

        return redirect()->to(Route::has($signIn) ? route($signIn) : url($signIn));
    }

    private function isExcluded(Request $request): bool
    {
        $routes = [config('pixalink-session.sign_in_route', 'login'), ...(array) config('pixalink-session.except', [])];

        foreach (array_filter($routes) as $route) {
            if ($request->routeIs($route) || $request->is(ltrim($route, '/') ?: '/')) {
                return true;
            }
        }

        return false;
    }

    private function appliesTo(mixed $user): bool
    {
        if (app()->bound(self::ONLY_FOR)) {
            return (bool) app(self::ONLY_FOR)($user);
        }

        $class = config('pixalink-session.only_for');

        return $class === null || (bool) app($class)($user);
    }

    /**
     * Whether the request URL is on the app's own host, so returning to it
     * after signing in cannot send the person to another site.
     */
    private function isOwnHost(Request $request): bool
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: $request->getHost();

        return strcasecmp((string) parse_url($request->fullUrl(), PHP_URL_HOST), $host) === 0;
    }
}
