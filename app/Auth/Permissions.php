<?php

namespace App\Auth;

use Illuminate\Support\Facades\DB;

/**
 * The current user's permissions in the current church, read from the
 * database (has_permission) once per request. The database stays the judge:
 * this only decides which menus and buttons to show.
 */
class Permissions
{
    /** @var array<string, true>|null */
    private ?array $codes = null;

    public function has(string $code): bool
    {
        return isset($this->all()[$code]);
    }

    /** @return array<string, true> */
    public function all(): array
    {
        return $this->codes ??= array_fill_keys(
            DB::connection('staff')
                ->table('permissions')
                ->whereRaw('has_permission(code)')
                ->pluck('code')
                ->all(),
            true
        );
    }

    public function forget(): void
    {
        $this->codes = null;
    }
}
