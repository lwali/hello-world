<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SchemaRebuild extends Command
{
    protected $signature = 'schema:rebuild {--seed : Load the demo church and users afterwards} {--force : Do not ask}';

    protected $description = 'Empty the database and install every SQL part again (never on a live system)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refused: this would delete every church\'s records. It never runs in production.');

            return self::FAILURE;
        }

        $database = config('database.connections.owner.database');

        if (! $this->option('force') && ! $this->confirm("Delete everything in the database \"{$database}\" and install the schema again?")) {
            return self::FAILURE;
        }

        $owner = DB::connection(config('database.owner_connection'));
        // Back to what a newly created database looks like: an empty "public"
        // schema that every login may use (but only its owner may create in).
        $owner->unprepared('DROP SCHEMA IF EXISTS public CASCADE; DROP SCHEMA IF EXISTS laravel CASCADE; CREATE SCHEMA public; GRANT USAGE ON SCHEMA public TO PUBLIC;');
        DB::purge('staff');

        $this->call('migrate', ['--force' => true]);

        if ($this->option('seed')) {
            $this->call('db:seed', ['--force' => true]);
        }

        return self::SUCCESS;
    }
}
