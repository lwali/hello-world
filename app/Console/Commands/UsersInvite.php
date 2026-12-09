<?php

namespace App\Console\Commands;

use App\Auth\UserTokens;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class UsersInvite extends Command
{
    protected $signature = 'users:invite {username : The user\'s username or email}';

    protected $description = 'Make a one-week link with which a user sets their own password';

    public function handle(UserTokens $tokens): int
    {
        $user = DB::connection('staff')->table('users')
            ->where('username', $this->argument('username'))
            ->orWhere('email', $this->argument('username'))
            ->first();

        if (! $user || ! $user->is_active) {
            $this->error('No active user with that username or email.');

            return self::FAILURE;
        }

        $this->line("Send this link to {$user->full_name}. It works once, for 7 days:");
        $this->info(route('password.set', ['token' => $tokens->issue($user->id, 'invite')]));

        return self::SUCCESS;
    }
}
