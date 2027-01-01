<?php

namespace Pixalink\SocialitePixalink;

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Laravel\Socialite\Two\User as SocialiteUser;

class PixalinkSession
{
    /** Session key of the sign-in record. */
    public const KEY = 'pixalink_session';

    /**
     * Records a Pixalink sign-in in the session. Call it right after
     * Auth::login() in the OAuth callback, so EnsurePixalinkSession can
     * confirm the sign-in with Pixalink later.
     *
     * The access token is stored encrypted with the app key. The refresh
     * token is never stored.
     */
    public static function start(Request $request, SocialiteUser $user): void
    {
        $raw = $user->getRaw();
        $now = now()->getTimestamp();

        $session = $request->session();
        $session->regenerate();
        $session->put(self::KEY, [
            'id' => (string) $user->getId(),
            'organisation_id' => self::text($raw['organisation_id'] ?? null),
            'sid' => is_string($raw['oidc_sid'] ?? null) ? $raw['oidc_sid'] : null,
            'user' => Auth::guard(self::guard())->id(),
            'signed_in_at' => $now,
            'checked_at' => $now,
            'retry_at' => null,
            'token' => Crypt::encryptString((string) $user->token),
        ]);
    }

    /**
     * Forgets the record of an earlier sign-in, so a new sign-in on the same
     * session, such as with a local password, never inherits its token.
     *
     * @internal Listens to the Login event.
     */
    public static function forgetEarlierSignIn(Login $event): void
    {
        $request = app('request');

        if ($event->guard === self::guard() && $request->hasSession()) {
            $request->session()->forget(self::KEY);
        }
    }

    /**
     * The guard whose sign-ins are checked.
     */
    public static function guard(): string
    {
        return config('pixalink-session.guard') ?: Auth::getDefaultDriver();
    }

    /**
     * Pixalink ids may arrive as numbers or strings; compare them as text.
     */
    public static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
