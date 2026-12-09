<?php

namespace Tests\Unit;

use App\Database\SqlSplitter;
use PHPUnit\Framework\TestCase;

class SqlSplitterTest extends TestCase
{
    public function test_it_splits_on_semicolons_outside_quotes_comments_and_function_bodies(): void
    {
        $sql = <<<'SQL'
        -- a comment; with a semicolon
        CREATE TABLE a (x text DEFAULT 'it''s; fine');
        /* block; comment /* nested; */ still; */
        CREATE FUNCTION f() RETURNS void LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM 1; PERFORM 'a;b';
        END $$;
        CREATE FUNCTION g() RETURNS text LANGUAGE sql AS $body$ SELECT '$$;' $body$;
        SELECT "odd;name", E'esc\';aped' FROM t
        SQL;

        $statements = SqlSplitter::split($sql);

        $this->assertCount(4, $statements);
        $this->assertStringContainsString("'it''s; fine'", $statements[0]);
        $this->assertStringContainsString('END $$', $statements[1]);
        $this->assertStringStartsWith('CREATE FUNCTION g()', $statements[2]);
        $this->assertStringStartsWith('SELECT "odd;name"', $statements[3]);
    }

    public function test_every_numbered_part_splits_into_whole_statements(): void
    {
        $parts = glob(__DIR__.'/../../database/sql/[0-9][0-9][0-9]_*.sql');
        $this->assertNotEmpty($parts);

        foreach ($parts as $part) {
            $sql = file_get_contents($part);
            $this->assertDoesNotMatchRegularExpression('/^\\\\/m', $sql, basename($part).' uses a psql backslash command, which the installer does not run.');

            foreach (SqlSplitter::split($sql) as $statement) {
                // a statement cut inside a function body would leave an odd number of $$ marks
                $this->assertSame(0, substr_count($statement, '$$') % 2, basename($part).": split inside a function body:\n".substr($statement, 0, 200));
            }
        }
    }
}
