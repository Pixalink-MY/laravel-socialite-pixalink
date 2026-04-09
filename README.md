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
