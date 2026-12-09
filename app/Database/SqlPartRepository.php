<?php

namespace App\Database;

use Illuminate\Database\Migrations\DatabaseMigrationRepository;

/**
 * Keeps Laravel's record of installed parts in the "laravel" schema, apart
 * from the church data in "public".
 */
class SqlPartRepository extends DatabaseMigrationRepository
{
    public function createRepository()
    {
        if (str_contains($this->table, '.')) {
            $schema = explode('.', $this->table, 2)[0];
            $this->getConnection()->statement('CREATE SCHEMA IF NOT EXISTS "'.str_replace('"', '""', $schema).'"');
        }

        parent::createRepository();
    }
}
