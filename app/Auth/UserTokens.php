<?php

namespace App\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Invitation and password-reset links on the schema's `user_tokens` table.
 * Only a hash of the token is stored; the token itself exists only in the link.
 */
class UserTokens
{
    public const TTL_MINUTES = ['password_reset' => 60, 'invite' => 60 * 24 * 7];

    public function issue(string $userId, string $purpose): string
    {
        $token = Str::random(64);
        $db = DB::connection('staff');

        // a new link replaces any unused one of the same kind
        $db->table('user_tokens')->where('user_id', $userId)->where('purpose', $purpose)->whereNull('used_at')->delete();

        $db->insert(
            'insert into user_tokens (user_id, purpose, token_hash, expires_at) values (?, ?, ?, now() + make_interval(mins => ?))',
            [$userId, $purpose, $this->hash($token), self::TTL_MINUTES[$purpose]]
        );

        return $token;
    }

    /** The unused, unexpired token row for this link, with its user; or null. */
    public function find(string $token): ?object
    {
        return DB::connection('staff')->selectOne(
            "select t.id, t.user_id, t.purpose, u.username, u.full_name
               from user_tokens t join users u on u.id = t.user_id
              where t.token_hash = ? and t.purpose in ('password_reset', 'invite')
                and t.used_at is null and t.expires_at > now() and u.is_active",
            [$this->hash($token)]
        );
    }

    /** Set the password and use up the link, together or not at all. */
    public function redeem(string $token, string $password): bool
    {
        return DB::connection('staff')->transaction(function () use ($token, $password) {
            $used = DB::connection('staff')->selectOne(
                "update user_tokens t set used_at = now()
                   from users u
                  where u.id = t.user_id and u.is_active
                    and t.token_hash = ? and t.purpose in ('password_reset', 'invite')
                    and t.used_at is null and t.expires_at > now()
              returning t.user_id",
                [$this->hash($token)]
            );

            if (! $used) {
                return false;
            }

            Passwords::set($used->user_id, $password);

            return true;
        });
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
