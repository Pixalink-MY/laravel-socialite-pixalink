<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

use Illuminate\Support\Facades\Event;
use Pixalink\SocialitePixalink\PixalinkSessionEnded;

class BackChannelLogoutTest extends OidcTestCase
{
    private const URL = '/pixalink/oidc/backchannel-logout';

    public function test_valid_logout_token_fires_session_ended_without_csrf(): void
    {
        Event::fake([PixalinkSessionEnded::class]);

        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims())])->assertOk();

        Event::assertDispatched(PixalinkSessionEnded::class, fn ($e) => $e->reason === PixalinkSessionEnded::BACK_CHANNEL_LOGOUT
            && $e->pixalinkId === '100' && $e->sid === 'sid-1');
    }

    public function test_replayed_logout_token_is_refused(): void
    {
        Event::fake([PixalinkSessionEnded::class]);
        $token = $this->jwt($this->logoutClaims());

        $this->post(self::URL, ['logout_token' => $token])->assertOk();
        $this->post(self::URL, ['logout_token' => $token])->assertStatus(400);

        Event::assertDispatchedTimes(PixalinkSessionEnded::class, 1);
    }

    public function test_invalid_logout_tokens_are_refused_with_400(): void
    {
        Event::fake([PixalinkSessionEnded::class]);
        [$otherKey] = $this->makeKey('kid-1');

        $this->post(self::URL)->assertStatus(400);
        $this->post(self::URL, ['logout_token' => 'garbage'])->assertStatus(400);
        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims(), $otherKey)])->assertStatus(400);
        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims(['aud' => 'other']))])->assertStatus(400);
        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims(['nonce' => 'x']))])->assertStatus(400);

        Event::assertNotDispatched(PixalinkSessionEnded::class);
    }
}
