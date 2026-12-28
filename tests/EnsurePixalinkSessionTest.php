<?php

namespace Pixalink\SocialitePixalink\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Pixalink\SocialitePixalink\EnsurePixalinkSession;
use Pixalink\SocialitePixalink\PixalinkSessionEnded;

class EnsurePixalinkSessionTest extends TestCase
{
    private const USER_URL = 'https://pixalink.test/api/user';

    private int $calls = 0;

    /** @var list<mixed> Responses Pixalink gives, in order; the last one repeats. */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Event::fake([PixalinkSessionEnded::class]);
        Http::preventStrayRequests();
        Http::fake([self::USER_URL => function () {
            $this->calls++;
            $answer = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? null);

            return is_callable($answer) ? $answer() : $answer;
        }]);
        $this->pixalinkAnswers($this->goodAnswer());
    }

    private function pixalinkAnswers(mixed ...$answers): void
    {
        $this->answers = $answers;
    }

    private function goodAnswer(array $overrides = []): mixed
    {
        return Http::response(array_merge([
            'id' => 100,
            'organisation_id' => 'org-7',
            'name' => 'Aisha Rahman',
            'email' => 'aisha@example.com',
            'deleted_at' => null,
            'is_service_account' => false,
        ], $overrides));
    }

    private function unreachable(): callable
    {
        return fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    }

    private function signIn(): TestUser
    {
        $user = $this->createUser();
        $this->get('/auth/callback')->assertOk();
        $this->assertAuthenticatedAs($user);

        return $user;
    }

    private function assertSignedOutWith(string $reason): void
    {
        $this->assertGuest();
        Event::assertDispatched(PixalinkSessionEnded::class, fn (PixalinkSessionEnded $event) => $event->reason === $reason);
    }

    private function assertStillSignedIn(): void
    {
        $this->assertAuthenticated();
        Event::assertNotDispatched(PixalinkSessionEnded::class);
    }

    #[Test]
    public function a_good_check_keeps_the_person_signed_in_and_waits_for_the_interval(): void
    {
        $this->signIn();

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertOk()->assertSee('dashboard');
        $this->assertSame(1, $this->calls);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::USER_URL
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && $request->hasHeader('Accept', 'application/json'));

        $this->travel(300)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);
        $this->assertStillSignedIn();
    }

    #[Test]
    public function the_check_runs_only_after_the_interval_has_passed(): void
    {
        $this->signIn();

        $this->travel(300)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(0, $this->calls);

        $this->travel(1)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);
    }

    #[Test]
    public function a_revoked_token_signs_out_a_page_request_and_returns_to_the_page_afterwards(): void
    {
        $this->signIn();
        $this->pixalinkAnswers(Http::response(['message' => 'Unauthenticated.'], 401));

        $this->travel(301)->seconds();
        $this->get('/dashboard?tab=2')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::REFUSED);
        $this->assertSame('http://localhost/dashboard?tab=2', session('url.intended'));
    }

    #[Test]
    public function a_revoked_token_answers_a_livewire_call_with_401(): void
    {
        $this->signIn();
        $this->pixalinkAnswers(Http::response(['message' => 'Unauthenticated.'], 401));

        $this->travel(301)->seconds();
        $this->post('/livewire/update', [], ['X-Livewire' => 'true'])
            ->assertStatus(401)
            ->assertHeaderMissing('Location');

        $this->assertSignedOutWith(PixalinkSessionEnded::REFUSED);
        $this->assertNull(session('url.intended'));
    }

    #[Test]
    public function a_json_request_gets_401(): void
    {
        $this->signIn();
        $this->pixalinkAnswers(Http::response([], 403));

        $this->travel(301)->seconds();
        $this->getJson('/dashboard')->assertStatus(401)->assertJson(['message' => 'Unauthenticated.']);

        $this->assertSignedOutWith(PixalinkSessionEnded::REFUSED);
    }

    #[Test]
    public function a_form_post_is_not_used_as_the_return_address(): void
    {
        $this->signIn();
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $this->post('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertGuest();
        $this->assertNull(session('url.intended'));
    }

    #[Test]
    public function a_return_address_on_another_host_is_refused(): void
    {
        $this->signIn();
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $response = $this->get('http://evil.example/dashboard');

        $response->assertRedirect();
        $this->assertSame('/login', parse_url($response->headers->get('Location'), PHP_URL_PATH));
        $this->assertGuest();
        $this->assertNull(session('url.intended'));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function refusingAnswers(): array
    {
        return [
            '401' => [fn () => Http::response([], 401), PixalinkSessionEnded::REFUSED],
            '403' => [fn () => Http::response([], 403), PixalinkSessionEnded::REFUSED],
            'account deleted' => [['deleted_at' => '2026-12-27T10:00:00Z'], PixalinkSessionEnded::REFUSED],
            'service account' => [['is_service_account' => true], PixalinkSessionEnded::REFUSED],
            'another person' => [['id' => 200], PixalinkSessionEnded::OTHER_ACCOUNT],
            'another organisation' => [['organisation_id' => 'org-8'], PixalinkSessionEnded::OTHER_ACCOUNT],
            'organisation removed' => [['organisation_id' => null], PixalinkSessionEnded::OTHER_ACCOUNT],
        ];
    }

    #[Test]
    #[DataProvider('refusingAnswers')]
    public function pixalink_refusing_the_sign_in_signs_out(mixed $answer, string $reason): void
    {
        $this->signIn();
        $this->pixalinkAnswers(is_array($answer) ? $this->goodAnswer($answer) : $answer());

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith($reason);
    }

    #[Test]
    public function the_same_id_as_text_is_the_same_person(): void
    {
        $this->signIn();
        $this->pixalinkAnswers($this->goodAnswer(['id' => '100']));

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertOk();

        $this->assertStillSignedIn();
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function failingAnswers(): array
    {
        return [
            'unreachable' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
            '500' => [fn () => Http::response('Server Error', 500)],
            '502' => [fn () => Http::response('Bad Gateway', 502)],
            '429' => [fn () => Http::response([], 429)],
            'broken json' => [fn () => Http::response('<html>maintenance</html>', 200)],
            'no id' => [fn () => Http::response(['name' => 'Aisha'], 200)],
            '404' => [fn () => Http::response([], 404)],
        ];
    }

    #[Test]
    #[DataProvider('failingAnswers')]
    public function a_failed_check_keeps_the_person_signed_in_and_retries_after_a_minute(callable $answer): void
    {
        Exceptions::fake();
        $this->signIn();
        $this->pixalinkAnswers($answer(), $this->goodAnswer());

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);

        $this->travel(59)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);

        $this->travel(1)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(2, $this->calls);

        $this->assertStillSignedIn();
        Exceptions::assertNothingReported();
    }

    #[Test]
    public function pixalink_down_for_ten_minutes_signs_nobody_out(): void
    {
        $this->signIn();

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertOk();

        // Pixalink goes down; the person keeps working, one request a minute.
        $this->pixalinkAnswers($this->unreachable());
        for ($minute = 1; $minute <= 10; $minute++) {
            $this->travel(1)->minutes();
            $this->get('/dashboard')->assertOk();
            $this->assertAuthenticated();
        }

        // Checks at minute 6 (first past the interval) and 7 to 10 (one retry a minute) failed.
        $this->assertSame(1 + 5, $this->calls);

        $this->pixalinkAnswers($this->goodAnswer());
        $this->travel(1)->minutes();
        $this->get('/dashboard')->assertOk();

        $this->assertStillSignedIn();
        $this->assertSame(7, $this->calls);
    }

    #[Test]
    public function failures_for_exactly_the_grace_time_keep_the_person_signed_in(): void
    {
        $this->signIn();
        $this->pixalinkAnswers($this->unreachable());

        $this->travel(3600)->seconds();
        $this->get('/dashboard')->assertOk();

        $this->assertStillSignedIn();
    }

    #[Test]
    public function failures_past_the_grace_time_sign_out(): void
    {
        $this->signIn();
        $this->pixalinkAnswers(Http::response([], 503));

        $this->travel(3601)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::UNREACHABLE);
    }

    #[Test]
    public function the_grace_time_counts_from_the_last_good_check(): void
    {
        $this->signIn();

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertOk();

        $this->pixalinkAnswers($this->unreachable());
        $this->travel(3600)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertAuthenticated();

        $this->travel(60)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');
        $this->assertSignedOutWith(PixalinkSessionEnded::UNREACHABLE);
    }

    #[Test]
    public function a_sign_in_lasts_exactly_the_maximum_age(): void
    {
        $this->signIn();

        $this->travel(12)->hours();
        $this->get('/dashboard')->assertOk();
        $this->assertStillSignedIn();

        $this->travel(1)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');
        $this->assertSignedOutWith(PixalinkSessionEnded::TOO_OLD);
    }

    #[Test]
    public function good_checks_do_not_extend_the_maximum_age(): void
    {
        $this->signIn();

        for ($hour = 1; $hour <= 12; $hour++) {
            $this->travel(1)->hours();
            $this->get('/dashboard')->assertOk();
        }

        $this->travel(1)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');
        $this->assertSignedOutWith(PixalinkSessionEnded::TOO_OLD);
    }

    #[Test]
    public function config_changes_the_limits(): void
    {
        config([
            'pixalink-session.check_interval' => 60,
            'pixalink-session.max_age' => 120,
            'pixalink-session.sign_in_route' => '/auth/pixalink',
        ]);
        $this->signIn();

        $this->travel(61)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);

        $this->travel(60)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/auth/pixalink');
        $this->assertSignedOutWith(PixalinkSessionEnded::TOO_OLD);
    }

    #[Test]
    public function a_sign_in_without_a_record_is_signed_out(): void
    {
        $this->signInLocally($this->createUser());

        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::NO_RECORD);
        $this->assertSame(0, $this->calls);
    }

    #[Test]
    public function a_record_of_another_person_is_not_used(): void
    {
        $this->signIn();
        $record = session('pixalink_session');
        $other = TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']);
        $this->signInLocally($other);
        session(['pixalink_session' => $record]);

        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::OTHER_ACCOUNT);
        $this->assertSame(0, $this->calls);
    }

    #[Test]
    public function a_copied_remember_cookie_from_before_opens_nothing(): void
    {
        $user = $this->createUser();
        $user->forceFill(['remember_token' => 'remember-me-token'])->save();
        $guard = Auth::guard('web');
        $cookie = $guard->getRecallerName();

        $response = $this->withCookie($cookie, $user->id.'|remember-me-token|'.$user->getAuthPassword())
            ->get('/dashboard');

        $response->assertRedirect('http://localhost/login');
        $this->assertSignedOutWith(PixalinkSessionEnded::NO_RECORD);
        $forgotten = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $cookie);
        $this->assertNotNull($forgotten, 'The remember cookie is deleted.');
        $this->assertTrue($forgotten->isCleared());
        $this->assertNotSame('remember-me-token', $user->fresh()->remember_token);

        // The same copied cookie on a route without the middleware.
        $this->withCookie($cookie, $user->id.'|remember-me-token|'.$user->getAuthPassword())
            ->get('/whoami')
            ->assertSee('guest');
    }

    #[Test]
    public function a_new_sign_in_on_the_same_session_drops_the_earlier_record(): void
    {
        $this->signIn();
        $other = TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']);

        $this->signInLocally($other);

        $this->assertNull(session('pixalink_session'));
    }

    #[Test]
    public function signing_out_starts_a_new_session_with_a_new_csrf_token(): void
    {
        $this->signIn();
        $store = $this->app['session.store'];
        $oldId = $store->getId();
        $oldToken = $store->token();
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertRedirect();

        $this->assertNotSame($oldId, $store->getId());
        $this->assertNotSame($oldToken, $store->token());
        $this->assertNull($store->get('pixalink_session'));
        $this->assertNull($store->get(Auth::guard('web')->getName()));
    }

    #[Test]
    public function parallel_requests_make_one_check(): void
    {
        $this->signIn();
        $this->travel(301)->seconds();

        // Another request of the same session holds the check right now.
        $lock = Cache::lock('pixalink-session:'.hash('sha256', $this->app['session.store']->getId()), 10);
        $this->assertTrue($lock->get());

        $this->get('/dashboard')->assertOk();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(0, $this->calls);

        $lock->release();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);

        // A request that started before the check saves its older copy of the session.
        $store = $this->app['session.store'];
        $store->put('pixalink_session.checked_at', now()->subSeconds(301)->getTimestamp());

        $this->travel(59)->seconds();
        $this->get('/dashboard')->assertOk();
        $this->assertSame(1, $this->calls);
        $this->assertStillSignedIn();
    }

    #[Test]
    public function a_request_that_saves_the_session_after_a_sign_out_does_not_bring_it_back(): void
    {
        $this->signIn();
        $store = $this->app['session.store'];
        $oldId = $store->getId();
        $oldSession = $store->all();
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');
        $this->assertSame(1, $this->calls);

        // A slower request of the old session saves it after the sign-out.
        $store->setId($oldId);
        $store->replace($oldSession);

        $this->get('/dashboard')->assertRedirect('http://localhost/login');
        $this->assertGuest();
        $this->assertSame(1, $this->calls);
    }

    #[Test]
    public function the_sign_in_and_callback_routes_are_left_alone(): void
    {
        $this->signInLocally($this->createUser());
        config(['pixalink-session.except' => ['auth.callback']]);
        $this->app['router']->middleware(['web', EnsurePixalinkSession::class])->group(function ($router) {
            $router->get('/login-guarded', fn () => 'sign-in page')->name('login');
            $router->get('/callback-guarded', fn () => 'callback')->name('auth.callback');
        });
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->get('/login-guarded')->assertOk();
        $this->get('/callback-guarded')->assertOk();

        $this->assertStillSignedIn();
    }

    #[Test]
    public function only_for_leaves_other_people_alone(): void
    {
        EnsurePixalinkSession::onlyFor(fn (TestUser $user) => $user->email !== 'local@example.com');
        $this->signInLocally(TestUser::query()->create(['name' => 'Local', 'email' => 'local@example.com', 'password' => 'x']));

        $this->get('/dashboard')->assertOk();
        $this->assertStillSignedIn();

        $this->signInLocally($this->createUser());
        $this->get('/dashboard')->assertRedirect('http://localhost/login');
        $this->assertSignedOutWith(PixalinkSessionEnded::NO_RECORD);
    }

    #[Test]
    public function only_for_can_be_a_class_in_config(): void
    {
        config(['pixalink-session.only_for' => OnlyPixalinkPeople::class]);
        $this->signInLocally(TestUser::query()->create(['name' => 'Local', 'email' => 'local@example.com', 'password' => 'x']));

        $this->get('/dashboard')->assertOk();

        $this->assertStillSignedIn();
    }

    #[Test]
    public function guests_are_left_alone(): void
    {
        $this->get('/dashboard')->assertOk();

        $this->assertGuest();
        Event::assertNotDispatched(PixalinkSessionEnded::class);
        $this->assertSame(0, $this->calls);
    }

    #[Test]
    public function the_token_stays_out_of_the_event_and_the_response(): void
    {
        Exceptions::fake();
        $this->signIn();
        $this->pixalinkAnswers(fn () => throw new ConnectionException('Could not reach '.self::USER_URL));

        $this->travel(3601)->seconds();
        $response = $this->get('/dashboard');

        $event = Event::dispatched(PixalinkSessionEnded::class)->first()[0];
        $this->assertSame(PixalinkSessionEnded::UNREACHABLE, $event->reason);
        $serialized = serialize($event).json_encode($event);
        $this->assertStringNotContainsString(self::TOKEN, $serialized);
        $this->assertStringNotContainsString('aisha@example.com', $serialized);
        $this->assertStringNotContainsString(self::TOKEN, (string) $response->baseResponse);
        Exceptions::assertNothingReported();
    }

    private function admin(): TestUser
    {
        return TestUser::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x']);
    }

    /**
     * Staff switch to another local user by swapping the id in the session,
     * without a Login event, as impersonation packages do.
     */
    private function impersonate(TestUser $impersonator, TestUser $target): void
    {
        $store = $this->app['session.store'];
        $store->put(Auth::guard('web')->getName(), $target->id);
        $store->put('impersonator_id', $impersonator->id);
        $store->save();
    }

    private function checkAsImpersonator(): void
    {
        EnsurePixalinkSession::checkAs(fn (TestUser $user) => session()->has('impersonator_id')
            ? TestUser::query()->find(session('impersonator_id'))
            : $user);
    }

    #[Test]
    public function without_check_as_an_impersonated_user_does_not_match_the_record(): void
    {
        $admin = $this->signIn();
        $this->impersonate($admin, TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']));

        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::OTHER_ACCOUNT);
    }

    #[Test]
    public function check_as_compares_the_person_behind_the_session_with_the_record(): void
    {
        $this->checkAsImpersonator();
        $admin = $this->signIn();
        $target = TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']);
        $this->impersonate($admin, $target);

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertOk();

        $this->assertAuthenticatedAs($target);
        $this->assertSame(1, $this->calls);
        Event::assertNotDispatched(PixalinkSessionEnded::class);
    }

    #[Test]
    public function only_for_gets_the_person_behind_the_session(): void
    {
        $this->checkAsImpersonator();
        EnsurePixalinkSession::onlyFor(fn (TestUser $user) => $user->email !== 'local@example.com');
        $admin = $this->signIn();
        $this->impersonate($admin, TestUser::query()->create(['name' => 'Local', 'email' => 'local@example.com', 'password' => 'x']));
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::REFUSED);
    }

    #[Test]
    public function the_event_names_the_person_behind_the_session(): void
    {
        $this->checkAsImpersonator();
        $admin = $this->signIn();
        $this->impersonate($admin, TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']));
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $this->get('/dashboard');

        Event::assertDispatched(PixalinkSessionEnded::class, fn (PixalinkSessionEnded $event) => $event->userId === $admin->id
            && $event->reason === PixalinkSessionEnded::REFUSED);
    }

    #[Test]
    public function signing_out_while_impersonating_ends_the_whole_session(): void
    {
        $this->checkAsImpersonator();
        $admin = $this->signIn();
        $this->impersonate($admin, TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']));
        $store = $this->app['session.store'];
        $oldId = $store->getId();
        $this->pixalinkAnswers(Http::response([], 401));

        $this->travel(301)->seconds();
        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertGuest();
        $this->assertNotSame($oldId, $store->getId());
        $this->assertNull($store->get('impersonator_id'));
        $this->assertNull($store->get('pixalink_session'));
        $this->get('/whoami')->assertSee('guest');
    }

    #[Test]
    public function the_remember_token_of_an_impersonated_user_is_never_touched(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['remember_token' => 'admin-token'])->save();
        $target = $this->createUser();
        $target->forceFill(['remember_token' => 'target-token'])->save();
        EnsurePixalinkSession::checkAs(fn () => TestUser::query()->find($admin->id));
        $cookie = Auth::guard('web')->getRecallerName();

        $this->withCookie($cookie, $target->id.'|target-token|'.$target->getAuthPassword())
            ->get('/dashboard')
            ->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::NO_RECORD);
        $this->assertSame('target-token', $target->fresh()->remember_token);
        $this->assertSame('admin-token', $admin->fresh()->remember_token);
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function brokenCheckAs(): array
    {
        return [
            'returns null' => [fn () => null],
            'throws' => [fn () => throw new \RuntimeException('lookup failed for aisha@example.com')],
            'returns no user' => [fn () => 'admin'],
        ];
    }

    #[Test]
    #[DataProvider('brokenCheckAs')]
    public function a_check_as_without_a_person_signs_out_and_reports_without_data(callable $hook): void
    {
        Exceptions::fake();
        $this->signIn();
        EnsurePixalinkSession::checkAs($hook);

        $this->get('/dashboard')->assertRedirect('http://localhost/login');

        $this->assertSignedOutWith(PixalinkSessionEnded::OTHER_ACCOUNT);
        Event::assertDispatched(PixalinkSessionEnded::class, fn (PixalinkSessionEnded $event) => $event->userId === null);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getPrevious() === null
            && ! str_contains($e->getMessage(), 'aisha@example.com')
            && ! str_contains(serialize(get_object_vars($e)), self::TOKEN));
        $this->assertSame(0, $this->calls);
    }

    #[Test]
    public function check_as_can_be_a_class_in_config(): void
    {
        config(['pixalink-session.check_as' => CheckAsImpersonator::class]);
        $admin = $this->signIn();
        $this->impersonate($admin, TestUser::query()->create(['name' => 'Ben', 'email' => 'ben@example.com', 'password' => 'x']));

        $this->get('/dashboard')->assertOk();

        $this->assertStillSignedIn();
    }
}

class OnlyPixalinkPeople
{
    public function __invoke(TestUser $user): bool
    {
        return $user->email !== 'local@example.com';
    }
}

class CheckAsImpersonator
{
    public function __invoke(TestUser $user): ?TestUser
    {
        return session()->has('impersonator_id') ? TestUser::query()->find(session('impersonator_id')) : $user;
    }
}
