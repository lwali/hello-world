<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A person who signs in. Reads the schema's own `users` table (part 002);
 * the table is defined in SQL and nowhere else.
 */
class User extends Authenticatable
{
    use HasUuids;

    protected $connection = 'staff';

    protected $table = 'users';

    public $timestamps = false;      // the database keeps created_at and updated_at

    protected $guarded = ['*'];      // changed only through the sign-in services

    protected $hidden = ['password_hash', 'mfa_secret'];

    protected function casts(): array
    {
        return [
            'must_change_password' => 'boolean',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function getAuthPasswordName()
    {
        return 'password_hash';
    }

    /** The schema has no remember-me column, so remember-me stays off. */
    public function getRememberTokenName()
    {
        return '';
    }
}
