<?php

namespace App\Banking\Statements;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * What a cell of a statement file says: a date, an amount or a text. Banks
 * and spreadsheets write the same thing many ways (a date as text or as
 * Excel's number of days, an amount with commas), so every layout reads its
 * cells through here.
 */
class Cells
{
    public static function text(mixed $cell): string
    {
        if ($cell instanceof DateTimeInterface) {
            return $cell->format('Y-m-d');
        }
        if (is_float($cell)) {
            $cell = floor($cell) === $cell && abs($cell) < 1e15 ? number_format($cell, 0, '', '') : (string) $cell;
        }
        if (is_bool($cell) || $cell === null) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $cell));
    }

    /** A heading as compared: "Value Date", "VALUE_DATE" and " value date" are all "value date". */
    public static function heading(mixed $cell): string
    {
        return trim(preg_replace('/[\s_.:]+/', ' ', strtolower(self::text($cell))));
    }

    /** The date as YYYY-MM-DD, or null when the cell is not a date. Day comes before month, as in Tanzania. */
    public static function date(mixed $cell): ?string
    {
        if ($cell instanceof DateTimeInterface) {
            return $cell->format('Y-m-d');
        }

        if (is_int($cell) || is_float($cell)) {
            // Excel's number of days since the end of 1899; only years a statement can have
            return $cell >= 32874 && $cell < 73051
                ? (new DateTimeImmutable('1899-12-30'))->modify('+'.(int) floor($cell).' days')->format('Y-m-d')
                : null;
        }

        $text = self::text($cell);

        if (is_numeric($text) && ! str_contains($text, '-')) {
            return self::date((float) $text);
        }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T].*)?$/', $text, $m)) {
            return self::ymd((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})(?:[ T].*)?$/', $text, $m)) {
            return self::ymd((int) $m[3], (int) $m[2], (int) $m[1]);
        }
        if (preg_match('/^(\d{1,2})[-\/. ]([A-Za-z]{3})[A-Za-z]*[-\/. ,]+(\d{4})(?:[ T].*)?$/', $text, $m)) {
            $month = array_search(strtolower($m[2]), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);

            return $month === false ? null : self::ymd((int) $m[3], $month + 1, (int) $m[1]);
        }

        return null;
    }

    private static function ymd(int $year, int $month, int $day): ?string
    {
        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** The amount, or null when the cell is not a number. An empty cell is nothing: 0. */
    public static function amount(mixed $cell): ?float
    {
        if (is_int($cell) || is_float($cell)) {
            return round((float) $cell, 2);
        }

        $text = self::text($cell);

        if ($text === '' || $text === '-') {
            return 0.0;
        }

        $negative = (bool) preg_match('/^\(.*\)$|^-|-$|\bDR$/i', $text);
        $digits = preg_replace('/[^0-9.]/', '', str_replace(',', '', $text));

        if ($digits === '' || ! is_numeric($digits) || preg_match('/[A-Za-z]{4,}/', $text)) {
            return null;
        }

        return round(($negative ? -1 : 1) * (float) $digits, 2);
    }
}
