<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Checks a username and password against the schema's `users` table and keeps
 * its lockout columns: failed_login_count, locked_until and last_login_at.
 */
class SignIn
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    /** @translated */
    private const GENERIC = 'The username or password is not correct.';

    /** @throws SignInFailed */
    public function attempt(string $username, string $password): User
    {
        $username = trim($username);

        $user = $username === '' ? null : User::query()
            ->where('username', $username)
            ->orWhere('email', $username)
            ->first();

        if (! $user || ! $user->is_active || $user->password_hash === null) {
            // Spend the same time as a real check, so the answer does not
            // reveal whether the username exists.
            password_verify($password, '$2y$12$C6UzMDM.H6dfI/f/IKcEeO6RwhA0KYqgZ5F0eF3J0nq1F8bXxbXxG');

            throw new SignInFailed(__(self::GENERIC));
        }

        if ($user->locked_until?->isFuture()) {
            throw new SignInFailed($this->lockedMessage($user));
        }

        if (! Passwords::matches($password, $user->password_hash)) {
            // One statement, so two wrong tries at the same moment both count.
            DB::connection('staff')->update(
                'update users
                    set failed_login_count = case when failed_login_count + 1 >= ? then 0 else failed_login_count + 1 end,
                        locked_until = case when failed_login_count + 1 >= ? then now() + make_interval(mins => ?) else locked_until end
                  where id = ?',
                [self::MAX_ATTEMPTS, self::MAX_ATTEMPTS, self::LOCK_MINUTES, $user->id]
            );

            $user->refresh();

            throw new SignInFailed($user->locked_until?->isFuture() ? $this->lockedMessage($user) : __(self::GENERIC));
        }

        $changes = ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => DB::raw('now()')];

        if (Hash::needsRehash($user->password_hash)) {
            $changes['password_hash'] = Hash::make($password);
        }

        DB::connection('staff')->table('users')->where('id', $user->id)->update($changes);

        return $user->refresh();
    }

    private function lockedMessage(User $user): string
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($user->locked_until) / 60));

        return trans_choice('Too many wrong tries. This account is locked for :count more minute.|Too many wrong tries. This account is locked for :count more minutes.', $minutes);
    }
}
