<?php

namespace App\Database;

use App\Exceptions\DatabaseRefusal;
use App\Support\Language;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Calls a database function. Every money step (issue, void, post, close,
 * approve) is done this way; the application never repeats the step in PHP.
 *
 * The call runs in a savepoint, so when the database refuses, the request's
 * transaction stays usable and the screen can show the database's own message
 * (in the user's language: see Language::refusal).
 */
class DatabaseFunction
{
    /**
     * @param  array<int|string, mixed>  $arguments  positional values, or name => value for named parameters
     * @return list<object> the rows the function returned
     *
     * @throws DatabaseRefusal
     */
    public static function call(string $function, array $arguments = [], string $connection = 'staff'): array
    {
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $function)) {
            throw new \InvalidArgumentException("Not a function name: {$function}");
        }

        $placeholders = [];
        foreach ($arguments as $name => $value) {
            if (is_string($name) && ! preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
                throw new \InvalidArgumentException("Not a parameter name: {$name}");
            }
            $placeholders[] = is_string($name) ? "{$name} => ?" : '?';
        }

        $sql = "select * from {$function}(".implode(', ', $placeholders).')';
        $db = DB::connection($connection);

        try {
            return $db->transaction(fn () => $db->select($sql, array_values($arguments)));
        } catch (QueryException $e) {
            throw new DatabaseRefusal(Language::refusal(self::message($e)), 0, $e);
        }
    }

    /** The first value of the first row, for functions that return one value. */
    public static function value(string $function, array $arguments = [], string $connection = 'staff'): mixed
    {
        $row = self::call($function, $arguments, $connection)[0] ?? null;

        return $row === null ? null : array_values((array) $row)[0] ?? null;
    }

    /** The database's message without the driver's prefix and context lines. */
    public static function message(QueryException $e): string
    {
        $text = $e->getPrevious()?->getMessage() ?? $e->getMessage();

        if (preg_match('/ERROR:\s+(.*?)(?:\n(?:CONTEXT|DETAIL|HINT|LINE|PL\/pgSQL)[^\n]*.*)?$/s', $text, $m)) {
            return trim($m[1]);
        }

        return trim($text);
    }
}
