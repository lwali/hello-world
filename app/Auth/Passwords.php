<?php

namespace App\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Password checks and changes on the schema's users.password_hash.
 * Only argon2id and bcrypt hashes are accepted; anything else (such as the old
 * system's MD5) never matches.
 */
class Passwords
{
    public const MIN_LENGTH = 10;

    public const ALLOWED = ['argon2id', 'bcrypt'];

    public static function matches(string $plain, ?string $hash): bool
    {
        if ($hash === null || ! in_array(password_get_info($hash)['algoName'], self::ALLOWED, true)) {
            return false;
        }

        return password_verify($plain, $hash);
    }

    public static function set(string $userId, string $plain): void
    {
        DB::connection('staff')->table('users')->where('id', $userId)->update([
            'password_hash' => Hash::make($plain),
            'must_change_password' => false,
            'password_changed_at' => DB::raw('now()'),
            'failed_login_count' => 0,
            'locked_until' => null,
        ]);
    }
}
