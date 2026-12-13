<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Makes a login a platform admin, creating it when it does not exist. Only
 * the platform operator can do this (the database refuses it to the app:
 * part 2), so it runs on the owner's connection, from the server's command
 * line. A new server has no demo users: this is how its first platform admin
 * is made. The person then sets their own password with the link from
 * `php artisan users:invite <username>`.
 */
class PlatformAdmin extends Command
{
    protected $signature = 'platform:admin {username : The login\'s username}
        {--name= : The person\'s full name, for a new login}
        {--email= : Their email address, for a new login}
        {--remove : Take the platform admin right away instead}';

    protected $description = 'Make a login a platform admin (the first one on a new server), or take that right away';

    public function handle(): int
    {
        $db = DB::connection(config('database.owner_connection'));
        $username = trim((string) $this->argument('username'));
        $user = $db->table('users')->where('username', $username)->first();

        if ($this->option('remove')) {
            if (! $user) {
                $this->error("No login is called {$username}.");

                return self::FAILURE;
            }
            $db->table('users')->where('id', $user->id)->update(['is_platform_admin' => false]);
            $this->info("{$user->full_name} is no longer a platform admin.");

            return self::SUCCESS;
        }

        if (! $user) {
            if (! $this->option('name')) {
                $this->error("No login is called {$username}. Give --name=\"Full Name\" (and --email=) to create it.");

                return self::FAILURE;
            }
            $db->table('users')->insert([
                'username' => $username, 'full_name' => trim((string) $this->option('name')),
                'email' => $this->option('email') ?: null, 'is_platform_admin' => true,
            ]);
            $this->info("The login {$username} was created as a platform admin.");
        } else {
            $db->table('users')->where('id', $user->id)->update(['is_platform_admin' => true, 'is_active' => true]);
            $this->info("{$user->full_name} is now a platform admin.");
        }

        $this->line("Next: php artisan users:invite {$username}   (prints the link with which they set their password)");

        return self::SUCCESS;
    }
}
