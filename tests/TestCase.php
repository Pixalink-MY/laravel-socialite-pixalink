<?php

namespace Pixalink\SocialitePixalink\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Two\User as SocialiteUser;
use Orchestra\Testbench\TestCase as Orchestra;
use Pixalink\SocialitePixalink\EnsurePixalinkSession;
use Pixalink\SocialitePixalink\PixalinkSession;
use Pixalink\SocialitePixalink\PixalinkSocialiteServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    public const TOKEN = 'access-token-7f3a9c';

    public const REFRESH_TOKEN = 'refresh-token-1b2d4e';

    protected function getPackageProviders($app): array
    {
        return [PixalinkSocialiteServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('services.pixalink.base_url', 'https://pixalink.test');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('auth.providers.users.model', TestUser::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->group(function () {
            Route::get('/login', fn () => 'sign-in page')->name('login');
            Route::get('/whoami', fn () => Auth::check() ? 'signed in' : 'guest');

            Route::get('/auth/callback', function (Request $request) {
                Auth::login(TestUser::query()->firstOrFail());
                PixalinkSession::start($request, static::socialiteUser());

                return 'signed in';
            })->name('auth.callback');

            Route::middleware(EnsurePixalinkSession::class)->group(function () {
                Route::get('/dashboard', fn () => 'dashboard');
                Route::post('/dashboard', fn () => 'saved');
                Route::post('/livewire/update', fn () => ['ok' => true]);
            });
        });
    }

    /**
     * Each test request starts with fresh guards, as a new PHP request or an
     * Octane request would, so the signed-in user comes from the session,
     * and sends the session cookie back as a browser does.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        $store = $this->app['session.store'];
        $name = $store->getName();
        $cookies[$name] = encrypt(CookieValuePrefix::create($name, $this->app['encrypter']->getKey()).$store->getId(), false);

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    public static function socialiteUser(array $overrides = []): SocialiteUser
    {
        $raw = array_merge([
            'id' => 100,
            'organisation_id' => 'org-7',
            'name' => 'Aisha Rahman',
            'email' => 'aisha@example.com',
            'deleted_at' => null,
            'is_service_account' => false,
        ], $overrides);

        return (new SocialiteUser)
            ->setRaw($raw)
            ->map([
                'id' => $raw['id'],
                'name' => $raw['name'],
                'email' => $raw['email'],
                'organisation_id' => $raw['organisation_id'],
            ])
            ->setToken(self::TOKEN)
            ->setRefreshToken(self::REFRESH_TOKEN);
    }

    /**
     * Signs in without Pixalink, as a sign-in from before this package
     * version or with a local password does.
     */
    protected function signInLocally(TestUser $user): void
    {
        Auth::guard('web')->login($user);
    }

    protected function createUser(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Aisha Rahman',
            'email' => 'aisha@example.com',
            'password' => 'not-used',
        ]);
    }
}
