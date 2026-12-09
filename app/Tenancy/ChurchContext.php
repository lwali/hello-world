<?php

namespace App\Tenancy;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Tells the database which church and which user a piece of work is for.
 *
 * The values are set with set_config(..., true), so they live only as long as
 * the surrounding transaction. They can never leak to the next request, job or
 * church on a reused connection (Octane, queue workers, a connection pooler).
 * Row-level security, permissions and the audit log in the database all read
 * these values; without them the app's login sees no church data at all.
 */
class ChurchContext
{
    private ?string $churchId = null;

    private ?string $userId = null;

    /** Set the values on a connection that is already inside a transaction. */
    public function apply(string $connection, ?string $churchId, ?string $userId, ?string $clientIp = null): void
    {
        $db = DB::connection($connection);

        if ($db->transactionLevel() === 0) {
            throw new \LogicException('The church and user can only be set inside a database transaction.');
        }

        $db->select(
            "select set_config('app.current_church_id', ?, true),
                    set_config('app.current_user_id', ?, true),
                    set_config('app.client_ip', ?, true)",
            [$churchId ?? '', $userId ?? '', $clientIp ?? '']
        );

        $this->churchId = $churchId;
        $this->userId = $userId;
    }

    /**
     * Run a piece of work for one church and user in its own transaction.
     * For queue jobs, console commands and tests; web requests get the same
     * through the SetDatabaseContext middleware.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(?string $churchId, ?string $userId, Closure $work, string $connection = 'staff', ?string $clientIp = null)
    {
        [$previousChurch, $previousUser] = [$this->churchId, $this->userId];

        try {
            return DB::connection($connection)->transaction(function () use ($connection, $churchId, $userId, $clientIp, $work) {
                $this->apply($connection, $churchId, $userId, $clientIp);

                return $work();
            });
        } finally {
            [$this->churchId, $this->userId] = [$previousChurch, $previousUser];
        }
    }

    public function forget(): void
    {
        $this->churchId = $this->userId = null;
    }

    public function churchId(): ?string
    {
        return $this->churchId;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    /**
     * Churches the user may work in, from the database's user_churches().
     *
     * @return array<string, string> church id => church name
     */
    public function churchesFor(string $userId): array
    {
        return collect(DB::connection('staff')->select('select church_id, church_name from user_churches(?) order by church_name', [$userId]))
            ->pluck('church_name', 'church_id')
            ->all();
    }
}
