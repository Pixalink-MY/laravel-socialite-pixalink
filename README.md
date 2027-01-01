# Pixalink Socialite Provider

Reusable Pixalink OAuth provider for Laravel Socialite.

## Installation

Add the package and configure `services.pixalink`:

```php
'pixalink' => [
    'base_url' => env('PIXALINK_OAUTH_BASE_URL'),
    'client_id' => env('PIXALINK_CLIENT_ID'),
    'client_secret' => env('PIXALINK_CLIENT_SECRET'),
    'redirect' => env('PIXALINK_REDIRECT_URI'),
],
```

The package registers the `pixalink` Socialite driver automatically through Laravel package discovery.

## Usage

```php
$socialiteUser = Socialite::driver('pixalink')->user();
```

This package only provides the OAuth driver. Each consuming app should keep its own user provisioning, role mapping, access control, and callback UX.

## Ending a sign-in when Pixalink ends it

Socialite only signs a person in. Without more, the app keeps them signed in for as long as its own session or remember cookie lasts, whatever happens to the account on Pixalink afterwards. Version 1.3.0 adds an optional check that asks Pixalink every few minutes whether the sign-in is still valid and signs the person out of the app when it is not.

Nothing changes for an app that does not call `PixalinkSession::start()` or use `EnsurePixalinkSession`.

### 1. Record the sign-in in the callback

Call `PixalinkSession::start()` right after `Auth::login()`. Sign in **without** remember: the check replaces the long remember cookie, and a sign-in lasts at most `max_age`.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Pixalink\SocialitePixalink\PixalinkSession;

public function callback(Request $request)
{
    $pixalinkUser = Socialite::driver('pixalink')->user();

    $user = User::where('pixalink_id', $pixalinkUser->getId())->firstOrFail();

    Auth::login($user); // without remember

    PixalinkSession::start($request, $pixalinkUser);

    return redirect()->intended('/');
}
```

`start()` gives the session a new id and keeps the Pixalink id, the organisation id, the time of sign-in, the time of the last check and the access token, encrypted with the app key. It never keeps the refresh token. Use a server-side session driver (redis, database, file), not the `cookie` driver, so the record never leaves the server. Any later sign-in on the same session, such as with a local password, drops the record.

### 2. Check signed-in requests

Add the middleware after the session and authentication middleware:

```php
use Pixalink\SocialitePixalink\EnsurePixalinkSession;

Route::middleware(['auth', EnsurePixalinkSession::class])->group(function () {
    // ...
});
```

In a Filament panel, add it as persistent auth middleware so it also runs on Livewire requests:

```php
use Filament\Http\Middleware\Authenticate;
use Pixalink\SocialitePixalink\EnsurePixalinkSession;

$panel->authMiddleware([
    Authenticate::class,
    EnsurePixalinkSession::class,
], isPersistent: true);
```

For each signed-in request the middleware:

- signs the person out when the session has no record from `start()`, including sign-ins from before this version and sign-ins through a remember cookie;
- signs the person out when the sign-in is older than `max_age`, counted from the sign-in, not from the last activity;
- after `check_interval`, asks Pixalink `GET /api/user` with the access token, and signs the person out when Pixalink answers 401 or 403, answers for another person or organisation, or the account is deleted or a service account;
- keeps the person signed in when Pixalink cannot be reached, answers 5xx or 429, or gives an answer it cannot read, and tries again after a minute. When Pixalink has not confirmed the sign-in for longer than `grace`, it signs the person out;
- makes one check per session at a time: other requests of the same session go on while a check runs. This uses an atomic cache lock, so the cache store must support locks (redis, database, memcached, file, array).

Signing out logs out of the guard on this device only, starts a new session with a new CSRF token and deletes the remember cookie. When the sign-in came from a remember cookie, the user's remember token is also replaced, so a copy of that cookie works nowhere in the app. A page request is redirected to `sign_in_route`; for a GET request on the app's own host (from `app.url`), the page is kept as the intended URL, so `redirect()->intended()` in the callback brings the person back to it. A Livewire or JSON request gets a 401 response.

To make Livewire reload the page on that 401 instead of showing an error window, add this script to the layout. In Filament, register it in the panel:

```php
use Filament\View\PanelsRenderHook;
use Illuminate\Support\HtmlString;

$panel->renderHook(PanelsRenderHook::BODY_END, fn () => new HtmlString(<<<'HTML'
    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.interceptRequest(({ onError }) => {
                onError(({ response, preventDefault }) => {
                    if (response.status === 401) {
                        preventDefault()
                        window.location.reload()
                    }
                })
            })
        })
    </script>
    HTML));
```

The reload is a page request without a sign-in, so the app's own authentication middleware sends the person to its sign-in page.

### Configuration

The defaults work without publishing the config file. To change them, publish it:

```bash
php artisan vendor:publish --tag=pixalink-session-config
```

| Key | Default | Meaning |
| --- | --- | --- |
| `guard` | default guard | The guard whose sign-ins are checked. |
| `check_interval` | `300` | Seconds between two checks with Pixalink. |
| `max_age` | `43200` | Seconds a sign-in lasts from the moment of signing in. |
| `grace` | `3600` | Seconds after the last good check during which Pixalink may be unreachable. |
| `sign_in_route` | `login` | Route name or path that signed-out page requests go to. It is never checked. In a Filament-only app, use the panel's login route, such as `filament.admin.auth.login`. |
| `except` | `[]` | Route names or paths that are never checked. Add the OAuth callback route here. |
| `only_for` | `null` | Invokable class that decides for whom the check applies. |

The numbers and the sign-in route can also be set with `PIXALINK_SESSION_CHECK_INTERVAL`, `PIXALINK_SESSION_MAX_AGE`, `PIXALINK_SESSION_GRACE`, `PIXALINK_SESSION_SIGN_IN_ROUTE` and `PIXALINK_SESSION_GUARD`.

### People who do not sign in with Pixalink

By default the check applies to everybody on the guard. When some people sign in with a local password, limit it in a service provider's `boot` method:

```php
use Pixalink\SocialitePixalink\EnsurePixalinkSession;

EnsurePixalinkSession::onlyFor(fn (User $user) => $user->pixalink_id !== null);
```

Or name an invokable class in the config, which also works with `config:cache`:

```php
'only_for' => App\Auth\SignsInWithPixalink::class,
```

```php
class SignsInWithPixalink
{
    public function __invoke(User $user): bool
    {
        return $user->pixalink_id !== null;
    }
}
```

### Audit log

Every sign-out dispatches `Pixalink\SocialitePixalink\PixalinkSessionEnded` with `reason`, `guard`, `userId` (the local user id) and `pixalinkId`. It holds no token and no email address.

| `reason` | Meaning |
| --- | --- |
| `no_record` | The session has no record from `PixalinkSession::start()`. |
| `too_old` | The sign-in is older than `max_age`. |
| `refused` | Pixalink refused the token, or the account is deleted or a service account. |
| `other_account` | Pixalink answered for another person or organisation, or the record belongs to another local user. |
| `unreachable` | Pixalink did not confirm the sign-in for longer than `grace`. |

```php
Event::listen(function (PixalinkSessionEnded $event) {
    AuditLog::record('signed_out', $event->userId, ['reason' => $event->reason]);
});
```

## OpenID Connect and back-channel logout

The provider can sign people in with OpenID Connect and end their sessions when
the identity provider sends a back-channel logout. Everything is off by default;
with the flags off, behaviour does not change.

Set these keys in the host app (each maps to `config/pixalink-session.php`, key `oidc`):

| Env key | Default | Effect |
| --- | --- | --- |
| `PIXALINK_OIDC_ENABLED` | `false` | Request scopes `openid email profile`, send a nonce, and refuse the sign-in unless the ID token passes every check. |
| `PIXALINK_OIDC_PKCE` | `false` | Use PKCE (S256) on the authorize request. Needs `PIXALINK_OIDC_ENABLED`. |
| `PIXALINK_OIDC_BACKCHANNEL_LOGOUT` | `false` | Register the back-channel logout route. |
| `PIXALINK_OIDC_ISSUER` | `services.pixalink.base_url` | Issuer the tokens must carry. |
| `PIXALINK_OIDC_LEEWAY` | `30` | Seconds of clock skew allowed for `exp` and `iat`. |
| `PIXALINK_OIDC_JWKS_TTL` | `3600` | Seconds the discovery document and signing keys are cached. |
| `PIXALINK_OIDC_BACKCHANNEL_PATH` | `pixalink/oidc/backchannel-logout` | Path of the logout route. |
| `PIXALINK_OIDC_BACKCHANNEL_RATE_LIMIT` | `60,1` | Requests and minutes for the route's throttle. |
| `PIXALINK_OIDC_LOGOUT_MAX_AGE` | `300` | Seconds a logout token's `iat` may differ from the clock. |
| `PIXALINK_OIDC_JTI_TTL` | `3600` | Seconds a logout token id is remembered to refuse replays. |

The OAuth client id in `services.pixalink.client_id` is the audience the tokens must carry.
The app's cache store remembers used logout token ids, so use a store shared by all servers.

### ID token checks

With OIDC on, `user()` fetches `{issuer}/.well-known/openid-configuration`, caches the key set
(and refetches it once for an unknown `kid`), and throws
`Pixalink\SocialitePixalink\Oidc\InvalidTokenException` unless the ID token has a valid RS256
signature, the right `iss` and `aud`, a current `exp` and `iat`, and the nonce of this sign-in,
and its `sub` is the user that `/api/user` returns. Catch the exception in the callback and send the
person back to the sign-in page.

### Back-channel logout

Enable the flag, then register this URL (with your app's host) as the back-channel logout URI of
the client: `POST /pixalink/oidc/backchannel-logout`. The route has no CSRF check and is rate limited.
A valid logout token fires `PixalinkSessionEnded` with reason `PixalinkSessionEnded::BACK_CHANNEL_LOGOUT`,
`pixalinkId` set to the token's `sub` and `sid` to its session id. A replayed or invalid token gets a 400.

Sessions that use `EnsurePixalinkSession` are signed out on their next request (the event fires with the same reason). Sign-ins made after the logout are not affected. For sessions outside that middleware, listen to the event and end them:

```php
Event::listen(PixalinkSessionEnded::class, function (PixalinkSessionEnded $event) {
    if ($event->reason !== PixalinkSessionEnded::BACK_CHANNEL_LOGOUT) {
        return;
    }

    // Example for the database session driver: delete the sessions of the user
    // whose Pixalink id is $event->pixalinkId, then clear their remember token.
});
```

## Testing

```bash
composer install
composer test
```
