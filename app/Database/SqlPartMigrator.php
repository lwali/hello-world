<?php

namespace App\Database;

use Illuminate\Database\Migrations\Migrator;

/**
 * Laravel's migrator, pointed at the numbered SQL parts instead of PHP
 * migration files. `php artisan migrate` installs each part not yet recorded,
 * in order, through the owner connection. Adding a part to the schema is
 * adding its .sql file to database/sql; there is nothing else to write.
 */
class SqlPartMigrator extends Migrator
{
    public static function partsPath(): string
    {
        return database_path('sql');
    }

    /** {@inheritdoc} */
    public function getMigrationFiles($paths)
    {
        $files = [];

        foreach (glob(static::partsPath().'/[0-9][0-9][0-9]_*.sql') ?: [] as $file) {
            $files[$this->getMigrationName($file)] = $file;
        }

        ksort($files);

        return $files;
    }

    /** {@inheritdoc} */
    public function getMigrationName($path)
    {
        return basename($path, '.sql');
    }

    /** {@inheritdoc} */
    public function requireFiles(array $files)
    {
        // SQL parts are read when they run; there is no PHP to load.
    }

    /** {@inheritdoc} */
    protected function resolvePath(string $path)
    {
        return new SqlPartMigration($path);
    }

    /** {@inheritdoc} */
    public function setConnection($name)
    {
        // Always the owner connection unless one is named: the app's own
        // logins are not allowed to change the schema.
        parent::setConnection($name ?? config('database.owner_connection'));
    }
}
