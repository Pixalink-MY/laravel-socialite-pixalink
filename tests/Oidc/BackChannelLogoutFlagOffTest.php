<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

class BackChannelLogoutFlagOffTest extends OidcTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('pixalink-session.oidc.backchannel_logout', false);
    }

    public function test_route_is_absent_when_flag_is_off(): void
    {
        $this->post('/pixalink/oidc/backchannel-logout')->assertNotFound();
    }
}
