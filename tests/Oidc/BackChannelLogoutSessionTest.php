<?php

namespace Pixalink\SocialitePixalink\Tests\Oidc;

use Laravel\Socialite\Two\User as SocialiteUser;

class BackChannelLogoutSessionTest extends OidcTestCase
{
    private const URL = '/pixalink/oidc/backchannel-logout';

    public static function socialiteUser(array $overrides = []): SocialiteUser
    {
        return parent::socialiteUser($overrides + ['oidc_sid' => 'sid-1']);
    }

    private function signIn(): void
    {
        $this->createUser();
        $this->get('/auth/callback')->assertOk();
        $this->get('/dashboard')->assertOk();
    }

    public function test_logout_by_sid_signs_out_that_session(): void
    {
        $this->signIn();
        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims(['sub' => '555']))])->assertOk();

        $this->get('/dashboard')->assertRedirect();
    }

    public function test_logout_by_sub_signs_out_earlier_sign_ins(): void
    {
        $this->signIn();
        $this->travel(-5)->seconds();
        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims(['sid' => 'other']))])->assertOk();
        $this->travelBack();

        $this->get('/dashboard')->assertRedirect();
    }

    public function test_logout_for_another_session_and_person_keeps_session(): void
    {
        $this->signIn();
        $this->post(self::URL, ['logout_token' => $this->jwt($this->logoutClaims(['sid' => 'other', 'sub' => '555']))])->assertOk();

        $this->get('/dashboard')->assertOk();
    }
}
