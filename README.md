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
| `check_as` | `null` | Invokable class that returns the person behind the session, for impersonation. |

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

### Impersonation

Some apps let staff act as another local user by swapping the user id in the session, without a `Login` event. The check then sees a user whose id does not match the sign-in record and signs the session out. To check the person behind the session instead, tell the middleware who that is, in a service provider's `boot` method:

```php
use Pixalink\SocialitePixalink\EnsurePixalinkSession;

EnsurePixalinkSession::checkAs(fn (User $user) => session()->has('impersonator_id')
    ? User::find(session('impersonator_id'))
    : $user);
```

Or name an invokable class in the config, which also works with `config:cache`:

```php
'check_as' => App\Auth\PersonBehindSession::class,
```

The callback receives the guard's user and returns the person who signed in with Pixalink. By default that is the guard's user. The returned person is used for `onlyFor` / `only_for`, for the comparison with the sign-in record, and as `userId` in `PixalinkSessionEnded`. A remember token is replaced on sign-out only when the guard's user is that person, so an impersonated user's token is never touched.

When the callback returns `null` or something that is not a user, or throws, the session is signed out with `other_account`, and a `RuntimeException` without the original message or data is reported. Signing out while impersonating ends the whole session, including the impersonation.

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

## Testing

```bash
composer install
composer test
```
