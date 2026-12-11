<?php

namespace Tests;

use App\Auth\Permissions;
use App\Models\User;
use App\Tenancy\ChurchContext;
use Closure;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Tests run on PostgreSQL with the real SQL parts installed. The test database
 * is emptied, installed with `php artisan migrate` and given the demo data once
 * per test run; the database's own rules are what is being tested.
 */
abstract class TestCase extends BaseTestCase
{
    private static bool $installed = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // No test may reach a real SMS gateway or any other outside service.
        Http::preventStrayRequests();

        if (! self::$installed) {
            if (! str_ends_with((string) config('database.connections.owner.database'), '_test')) {
                $this->fail('Refusing to rebuild a database whose name does not end in _test.');
            }

            $this->artisan('schema:rebuild', ['--seed' => true, '--force' => true])->assertSuccessful();
            self::$installed = true;
        }

        // Each test starts with clean sign-in state for the demo users, working in English
        // (the demo church is a Swahili one; LanguageTest sets a user or the church to Swahili).
        $this->owner()->update('update users set failed_login_count = 0, locked_until = null, must_change_password = false, is_active = true, language = ?, password_hash = ? ', ['en', self::demoHash()]);
        $this->owner()->delete('delete from user_tokens');
    }

    protected function tearDown(): void
    {
        foreach (['staff', 'member', 'worker', 'owner'] as $name) {
            DB::connection($name)->rollBack(0);
            DB::disconnect($name);
        }

        parent::tearDown();
    }

    private static ?string $demoHash = null;

    protected static function demoHash(): string
    {
        return self::$demoHash ??= password_hash(Demo::DEMO_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    protected function owner()
    {
        return DB::connection('owner');
    }

    protected function userId(string $username): string
    {
        return Demo::USERS[$username][0];
    }

    protected function user(string $username): User
    {
        return User::findOrFail($this->userId($username));
    }

    /** Do something on the staff connection as a user of a church. */
    protected function asUser(string $username, Closure $work, string $church = Demo::CHURCH_A)
    {
        app(Permissions::class)->forget();     // asked afresh for each user, as on each request

        return app(ChurchContext::class)->run($church, $this->userId($username), $work);
    }

    /**
     * Drive a Livewire screen as a signed-in user. Livewire's test helper skips
     * the web middleware, so this does what SetDatabaseContext does for a real
     * request: one transaction with the church and user set, committed at the end.
     * Look at the result through owner() after it returns.
     */
    protected function onScreen(string $username, Closure $work, ?string $church = Demo::CHURCH_A)
    {
        $this->signedIn($username, $church);
        app(Permissions::class)->forget();

        try {
            return app(ChurchContext::class)->run($church, $this->userId($username), $work);
        } finally {
            app(Permissions::class)->forget();
        }
    }

    /** Sign in for HTTP tests, already inside a church. */
    protected function signedIn(string $username, ?string $church = Demo::CHURCH_A): static
    {
        $this->actingAs($this->user($username));

        return $church ? $this->withSession(['church_id' => $church]) : $this;
    }
}
