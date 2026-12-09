<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SchemaInstallTest extends TestCase
{
    public function test_migrate_installs_every_numbered_sql_part_in_order(): void
    {
        $parts = array_map(fn ($path) => basename($path, '.sql'), glob(database_path('sql/[0-9][0-9][0-9]_*.sql')));
        sort($parts);

        $installed = $this->owner()->table('laravel.migrations')->orderBy('id')->pluck('migration')->all();

        $this->assertNotEmpty($parts);
        $this->assertSame($parts, $installed);
    }

    public function test_part_numbers_have_no_gaps_or_duplicates(): void
    {
        $numbers = array_map(fn ($path) => (int) substr(basename($path), 0, 3), glob(database_path('sql/[0-9][0-9][0-9]_*.sql')));
        sort($numbers);

        $this->assertSame(range(1, count($numbers)), $numbers);
    }

    public function test_no_table_is_defined_in_php(): void
    {
        $this->assertDirectoryDoesNotExist(database_path('migrations'));

        foreach (File::allFiles([app_path(), database_path('seeders')]) as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/Schema::(create|table|drop)|CREATE\s+TABLE|ALTER\s+TABLE/i',
                $file->getContents(),
                $file->getRelativePathname().' defines or changes a table. Tables are defined only in database/sql.'
            );
        }
    }

    public function test_laravels_own_tables_stay_out_of_the_church_schema(): void
    {
        $tables = $this->owner()->table('information_schema.tables')->where('table_schema', 'public')->pluck('table_name')->all();

        foreach (['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'failed_jobs', 'job_batches', 'password_reset_tokens'] as $laravelTable) {
            $this->assertNotContains($laravelTable, $tables);
        }

        $this->assertContains('receipts', $tables);
    }
}
