<?php

namespace Pixalink\SocialitePixalink;

use SocialiteProviders\Manager\SocialiteWasCalled;

class PixalinkExtendSocialite
{
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite(PixalinkProvider::IDENTIFIER, PixalinkProvider::class);
    }
}
