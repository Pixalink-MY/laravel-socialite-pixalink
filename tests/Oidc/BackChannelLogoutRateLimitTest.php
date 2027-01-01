<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

class BackChannelLogoutRateLimitTest extends OidcTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('pixalink-session.oidc.backchannel_rate_limit', '2,1');
    }

    public function test_route_is_rate_limited(): void
    {
        $url = '/pixalink/oidc/backchannel-logout';

        $this->post($url)->assertStatus(400);
        $this->post($url)->assertStatus(400);
        $this->post($url)->assertStatus(429);
    }
}
