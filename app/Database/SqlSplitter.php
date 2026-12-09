<?php

namespace App\Database;

/**
 * Splits a PostgreSQL script into its statements, the way psql does, so each
 * one runs and commits on its own. Some parts need that: for example a new
 * enum value cannot be used in the transaction that added it.
 *
 * Understands quoted strings, quoted identifiers, dollar-quoted bodies and
 * both comment styles. psql backslash commands are not supported, and the
 * numbered parts do not use them.
 */
class SqlSplitter
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        $statements = [];
        $start = 0;
        $i = 0;
        $n = strlen($sql);

        while ($i < $n) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($c === '-' && $next === '-') {                       // line comment
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $n : $end + 1;
            } elseif ($c === '/' && $next === '*') {                 // block comment (may nest)
                $depth = 1;
                $i += 2;
                while ($i < $n && $depth > 0) {
                    if ($sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*') {
                        $depth++;
                        $i += 2;
                    } elseif ($sql[$i] === '*' && ($sql[$i + 1] ?? '') === '/') {
                        $depth--;
                        $i += 2;
                    } else {
                        $i++;
                    }
                }
            } elseif ($c === "'" || $c === '"') {                    // string or quoted identifier
                $escapes = $c === "'" && $i > 0 && ($sql[$i - 1] === 'E' || $sql[$i - 1] === 'e')
                    && ($i < 2 || ! preg_match('/[A-Za-z0-9_]/', $sql[$i - 2]));
                $i++;
                while ($i < $n) {
                    if ($escapes && $sql[$i] === '\\') {
                        $i += 2;
                    } elseif ($sql[$i] === $c) {
                        if (($sql[$i + 1] ?? '') === $c) {
                            $i += 2;
                        } else {
                            $i++;
                            break;
                        }
                    } else {
                        $i++;
                    }
                }
            } elseif ($c === '$' && ($i === 0 || ! preg_match('/[A-Za-z0-9_$]/', $sql[$i - 1]))
                && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $m, 0, $i)) {   // dollar quote
                $end = strpos($sql, $m[0], $i + strlen($m[0]));
                $i = $end === false ? $n : $end + strlen($m[0]);
            } elseif ($c === ';') {
                self::push($statements, substr($sql, $start, $i - $start));
                $i++;
                $start = $i;
            } else {
                $i++;
            }
        }

        self::push($statements, substr($sql, $start));

        return $statements;
    }

    /** @param list<string> $statements */
    private static function push(array &$statements, string $statement): void
    {
        // Skip pieces that hold nothing but white space and comments.
        $bare = preg_replace('/--[^\n]*|\/\*.*?\*\//s', '', $statement);

        if (trim((string) $bare) !== '') {
            $statements[] = trim($statement);
        }
    }
}
