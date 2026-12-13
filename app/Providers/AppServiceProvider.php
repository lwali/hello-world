<?php

namespace App\Providers;

use App\Auth\Permissions;
use App\Conference\Conferences;
use App\Database\SqlPartMigrator;
use App\Database\SqlPartRepository;
use App\Member\MemberSession;
use App\Messaging\ProviderManager;
use App\Tenancy\ChurchContext;
use App\View\FrameComposer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // `php artisan migrate` installs the numbered SQL parts (database/sql)
        // through the owner connection, and records them in laravel.migrations.
        $this->app->extend('migration.repository', fn ($repository, $app) => new SqlPartRepository(
            $app['db'], $app['config']['database.migrations.table']
        ));

        $this->app->extend('migrator', fn ($migrator, $app) => new SqlPartMigrator(
            $app['migration.repository'], $app['db'], $app['files'], $app['events']
        ));

        // What the signed-in user may do, asked of the database once per request.
        $this->app->scoped(Permissions::class);

        $this->app->scoped(ChurchContext::class);

        // The conferences whose reports the user may open (part 43), asked once per request.
        $this->app->scoped(Conferences::class);

        $this->app->scoped(MemberSession::class);

        $this->app->singleton(ProviderManager::class);
    }

    public function boot(): void
    {
        View::composer('layouts.app', FrameComposer::class);

        // Permission codes such as "receipts.create" are decided by the
        // database's has_permission(); Laravel only passes the question on.
        Gate::before(function ($user, string $ability) {
            if (str_contains($ability, '.')) {
                return app(Permissions::class)->has($ability);
            }

            return null;
        });
    }
}
