<?php

namespace Pixalink\SocialitePixalink;

use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Pixalink\SocialitePixalink\Http\BackChannelLogoutController;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class PixalinkSocialiteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/pixalink-session.php', 'pixalink-session');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/pixalink-session.php' => config_path('pixalink-session.php'),
        ], 'pixalink-session-config');

        Event::listen(SocialiteWasCalled::class, PixalinkExtendSocialite::class);
        Event::listen(Login::class, [PixalinkSession::class, 'forgetEarlierSignIn']);

        if (config('pixalink-session.oidc.backchannel_logout', false) && ! $this->app->routesAreCached()) {
            Route::post(config('pixalink-session.oidc.backchannel_path', 'pixalink/oidc/backchannel-logout'), BackChannelLogoutController::class)
                ->middleware('throttle:'.config('pixalink-session.oidc.backchannel_rate_limit', '60,1'))
                ->name('pixalink.oidc.backchannel-logout');
        }
    }
}
