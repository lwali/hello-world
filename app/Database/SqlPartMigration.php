<?php

namespace App\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Installs one numbered SQL part exactly as it stands in database/sql.
 * The SQL file is the only definition of the schema; nothing is defined in PHP.
 */
class SqlPartMigration extends Migration
{
    /**
     * Each statement commits on its own, as it does when psql runs the file.
     * A part that fails half way leaves the database half changed: take a
     * backup before installing parts on a live database.
     */
    public $withinTransaction = false;

    public function __construct(public readonly string $path)
    {
        $this->connection = config('database.owner_connection');
    }

    public function up(): void
    {
        $sql = file_get_contents($this->path);

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("SQL part {$this->path} is missing or empty.");
        }

        $connection = DB::connection($this->connection);

        foreach (SqlSplitter::split($sql) as $number => $statement) {
            try {
                // Plain text, no prepared statement: exactly what psql would send.
                $connection->unprepared($statement);
            } catch (Throwable $e) {
                throw new RuntimeException(sprintf(
                    "%s failed at statement %d:\n%s\n\n%s",
                    basename($this->path), $number + 1, Str::limit($statement, 400), $e->getPrevious()?->getMessage() ?? $e->getMessage()
                ), 0, $e);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'SQL parts are not rolled back. Correct the schema with a new numbered part, '.
            'or rebuild a test database with `php artisan schema:rebuild`.'
        );
    }
}
