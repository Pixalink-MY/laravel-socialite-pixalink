<?php

namespace Pixalink\SocialitePixalink\Tests;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;

class PixalinkSessionTest extends TestCase
{
    #[Test]
    public function start_keeps_the_sign_in_in_the_session_with_the_token_encrypted(): void
    {
        $this->freezeSecond();
        $this->createUser();

        $response = $this->get('/auth/callback')->assertOk();

        $record = session('pixalink_session');
        $this->assertSame('100', $record['id']);
        $this->assertSame('org-7', $record['organisation_id']);
        $this->assertSame(now()->getTimestamp(), $record['signed_in_at']);
        $this->assertSame(now()->getTimestamp(), $record['checked_at']);
        $this->assertSame(self::TOKEN, Crypt::decryptString($record['token']));

        $session = serialize(session()->all());
        $this->assertStringNotContainsString(self::TOKEN, $session);
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, $session);
        $this->assertStringNotContainsString(self::TOKEN, (string) $response->baseResponse);
        $this->assertStringNotContainsString(self::REFRESH_TOKEN, (string) $response->baseResponse);
    }

    #[Test]
    public function start_gives_the_signed_in_person_a_new_session_id(): void
    {
        $this->createUser();
        $store = $this->app['session.store'];
        $store->start();
        $planted = $store->getId();

        $this->get('/auth/callback')->assertOk();

        $this->assertNotSame($planted, $store->getId());
        $this->assertNotNull($store->get('pixalink_session'));
    }

    #[Test]
    public function an_app_that_does_not_use_it_sees_no_change(): void
    {
        Route::middleware('web')->get('/plain', fn () => 'plain');
        $this->signInLocally($this->createUser());

        $this->get('/plain')->assertOk();

        $this->assertAuthenticated();
        $this->assertNull(session('pixalink_session'));
    }

    #[Test]
    public function the_config_has_safe_defaults_without_publishing(): void
    {
        $this->assertSame(300, config('pixalink-session.check_interval'));
        $this->assertSame(43200, config('pixalink-session.max_age'));
        $this->assertSame(3600, config('pixalink-session.grace'));
        $this->assertSame('login', config('pixalink-session.sign_in_route'));
        $this->assertNull(config('pixalink-session.guard'));
        $this->assertNull(config('pixalink-session.only_for'));
        $this->assertNull(config('pixalink-session.check_as'));
    }
}
