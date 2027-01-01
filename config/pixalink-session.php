<?php

return [

    /*
    | The guard whose sign-ins Pixalink confirms. null uses the default guard.
    */
    'guard' => env('PIXALINK_SESSION_GUARD'),

    /*
    | Seconds between two checks with Pixalink while the person is active.
    */
    'check_interval' => (int) env('PIXALINK_SESSION_CHECK_INTERVAL', 300),

    /*
    | Seconds a sign-in lasts, counted from the moment of signing in.
    | Activity does not extend it.
    */
    'max_age' => (int) env('PIXALINK_SESSION_MAX_AGE', 43200),

    /*
    | Seconds after the last good check during which Pixalink may be
    | unreachable without signing anybody out.
    */
    'grace' => (int) env('PIXALINK_SESSION_GRACE', 3600),

    /*
    | Where a signed-out page request is sent: a route name or a path.
    | Requests to this route are never checked.
    */
    'sign_in_route' => env('PIXALINK_SESSION_SIGN_IN_ROUTE', 'login'),

    /*
    | Route names or paths that are never checked, such as the OAuth callback.
    */
    'except' => [],

    /*
    | An invokable class that receives the signed-in user and returns whether
    | the check applies to them. null applies it to everybody on the guard.
    | EnsurePixalinkSession::onlyFor() takes precedence.
    */
    'only_for' => null,

    /*
    | OpenID Connect. Every flag is off by default; with all of them off the
    | package behaves as before.
    */
    'oidc' => [
        // Ask for scopes openid email profile, send a nonce and verify the ID token.
        'enabled' => (bool) env('PIXALINK_OIDC_ENABLED', false),

        // PKCE (S256) on the authorize request. Only applies when enabled.
        'pkce' => (bool) env('PIXALINK_OIDC_PKCE', false),

        // Register the back-channel logout route.
        'backchannel_logout' => (bool) env('PIXALINK_OIDC_BACKCHANNEL_LOGOUT', false),

        // The issuer in the tokens. null uses services.pixalink.base_url.
        'issuer' => env('PIXALINK_OIDC_ISSUER'),

        // Seconds of clock difference allowed when checking exp and iat.
        'leeway' => (int) env('PIXALINK_OIDC_LEEWAY', 30),

        // Seconds the discovery document and the signing keys are cached.
        'jwks_ttl' => (int) env('PIXALINK_OIDC_JWKS_TTL', 3600),

        // Path of the back-channel logout route, and its requests per minute.
        'backchannel_path' => env('PIXALINK_OIDC_BACKCHANNEL_PATH', 'pixalink/oidc/backchannel-logout'),
        'backchannel_rate_limit' => env('PIXALINK_OIDC_BACKCHANNEL_RATE_LIMIT', '60,1'),

        // Seconds a logout token may differ from the clock, and seconds its jti is remembered.
        'logout_max_age' => (int) env('PIXALINK_OIDC_LOGOUT_MAX_AGE', 300),
        'jti_ttl' => (int) env('PIXALINK_OIDC_JTI_TTL', 3600),
    ],

];
