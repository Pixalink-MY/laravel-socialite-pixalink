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
    | An invokable class that receives the guard's user and returns the person
    | behind the session, such as the staff member who impersonates that
    | user. null uses the guard's user. Returning null or throwing signs the
    | session out. EnsurePixalinkSession::checkAs() takes precedence.
    */
    'check_as' => null,

];
