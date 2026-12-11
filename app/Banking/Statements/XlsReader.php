<?php

namespace App\Banking\Statements;

use RuntimeException;

/**
 * Reads the cells of an old Excel workbook (.xls, the binary format of Excel
 * 97 to 2003), which is how some mobile money statements are still given out.
 *
 * Only what a statement needs: the text and numbers of each sheet, row by
 * row. Formats, formulas' own text, charts and the rest are passed over. A
 * date is returned as Excel keeps it, a number of days; the statement layout
 * that expects a date turns it into one (Cells::date).
 */
class XlsReader
{
    private const FREE = 0xFFFFFFFE;      // end of a chain of sectors

    /**
     * @return list<list<list<string|float|int>>> the rows of each sheet, in the workbook's order
     */
    public static function sheets(string $path): array
    {
        $file = file_get_contents($path);

        if ($file === false || strlen($file) < 512 || ! str_starts_with($file, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw new RuntimeException('Not an Excel 97-2003 workbook.');
        }

        return self::workbook(self::stream($file));
    }

    /** The workbook's own bytes, taken out of the file's container. */
    private static function stream(string $file): string
    {
        $sectorSize = 1 << self::u16($file, 30);
        $miniSize = 1 << self::u16($file, 32);
        $fatSectors = self::u32($file, 44);
        $directoryStart = self::u32($file, 48);
        $miniCutoff = self::u32($file, 56);
        $miniFatStart = self::u32($file, 60);
        $difatStart = self::u32($file, 68);
        $sector = fn (int $n) => substr($file, ($n + 1) * $sectorSize, $sectorSize);

        // where the table of sectors is kept: 109 places in the header, more in their own chain
        $places = [];
        for ($i = 0; $i < 109; $i++) {
            $places[] = self::u32($file, 76 + $i * 4);
        }
        for ($next = $difatStart, $guard = 0; $next < self::FREE && $guard < 10000; $guard++) {
            $data = $sector($next);
            for ($i = 0; $i < intdiv($sectorSize, 4) - 1; $i++) {
                $places[] = self::u32($data, $i * 4);
            }
            $next = self::u32($data, $sectorSize - 4);
        }

        $fat = '';
        foreach (array_slice(array_filter($places, fn ($n) => $n < self::FREE), 0, $fatSectors) as $n) {
            $fat .= $sector($n);
        }

        $chain = function (int $start, string $table, callable $read) {
            $out = '';
            $limit = intdiv(strlen($table), 4);
            for ($n = $start, $guard = 0; $n < self::FREE && $n < $limit && $guard <= $limit; $guard++) {
                $out .= $read($n);
                $n = self::u32($table, $n * 4);
            }

            return $out;
        };

        $directory = $chain($directoryStart, $fat, $sector);
        $root = null;
        $book = null;

        for ($at = 0; $at + 128 <= strlen($directory); $at += 128) {
            $length = self::u16($directory, $at + 64);
            $name = $length >= 2 ? mb_convert_encoding(substr($directory, $at, $length - 2), 'UTF-8', 'UTF-16LE') : '';
            $entry = ['start' => self::u32($directory, $at + 116), 'size' => self::u32($directory, $at + 120)];
            $type = ord($directory[$at + 66]);

            if ($type === 5) {
                $root = $entry;
            } elseif ($type === 2 && in_array(strtolower($name), ['workbook', 'book'], true) && ($book === null || strtolower($name) === 'workbook')) {
                $book = $entry;
            }
        }

        if ($book === null) {
            throw new RuntimeException('The workbook has no sheets that can be read.');
        }

        if ($book['size'] >= $miniCutoff || $root === null) {
            return substr($chain($book['start'], $fat, $sector), 0, $book['size']);
        }

        // a small workbook is kept in the container's "mini" sectors
        $miniFat = $chain($miniFatStart, $fat, $sector);
        $miniStream = $chain($root['start'], $fat, $sector);

        return substr($chain($book['start'], $miniFat, fn (int $n) => substr($miniStream, $n * $miniSize, $miniSize)), 0, $book['size']);
    }

    private static function workbook(string $book): array
    {
        $strings = [];
        $sheetAt = [];
        $size = strlen($book);

        // the workbook's own part: the shared strings and where each sheet starts
        for ($at = 0; $at + 4 <= $size;) {
            $id = self::u16($book, $at);
            $length = self::u16($book, $at + 2);
            $data = substr($book, $at + 4, $length);
            $at += 4 + $length;

            if ($id === 0x002F) {
                throw new RuntimeException('The workbook is protected with a password.');
            }
            if ($id === 0x0085 && $length >= 6 && ord($data[5]) === 0) {       // a worksheet (not a chart or a macro sheet)
                $sheetAt[] = self::u32($data, 0);
            }
            if ($id === 0x00FC) {
                $chunks = [$data];
                while ($at + 4 <= $size && self::u16($book, $at) === 0x003C) {
                    $more = self::u16($book, $at + 2);
                    $chunks[] = substr($book, $at + 4, $more);
                    $at += 4 + $more;
                }
                $strings = self::sharedStrings($chunks);
            }
            if ($id === 0x000A) {
                break;
            }
        }

        $sheets = [];
        foreach ($sheetAt as $start) {
            $sheets[] = self::sheet($book, $start, $strings);
        }

        return $sheets;
    }

    /** The cells of the sheet whose records start at $at. */
    private static function sheet(string $book, int $at, array $strings): array
    {
        $cells = [];
        $size = strlen($book);
        $waiting = null;       // the cell of a formula whose text result follows

        for ($first = true; $at + 4 <= $size; $first = false) {
            $id = self::u16($book, $at);
            $length = self::u16($book, $at + 2);
            $data = substr($book, $at + 4, $length);
            $at += 4 + $length;

            if ($id === 0x000A || ($id === 0x0809 && ! $first)) {
                break;
            }
            if ($length < 6) {
                continue;
            }

            $row = self::u16($data, 0);
            $col = self::u16($data, 2);

            switch ($id) {
                case 0x00FD:       // a shared string
                    $cells[$row][$col] = $strings[self::u32($data, 6)] ?? '';
                    break;
                case 0x0203:       // a number
                    $cells[$row][$col] = self::number(unpack('e', substr($data, 6, 8))[1]);
                    break;
                case 0x027E:       // a number, packed
                    $cells[$row][$col] = self::packed(self::u32($data, 6));
                    break;
                case 0x00BD:       // a run of packed numbers
                    for ($i = 4; $i + 6 <= $length - 2; $i += 6, $col++) {
                        $cells[$row][$col] = self::packed(self::u32($data, $i + 2));
                    }
                    break;
                case 0x0204:       // text kept in the cell
                    $cells[$row][$col] = self::text(substr($data, 6));
                    break;
                case 0x0006:       // a formula: its result
                    if ($length >= 14 && self::u16($data, 12) === 0xFFFF) {
                        $waiting = ord($data[6]) === 0 ? [$row, $col] : null;
                        $cells[$row][$col] = '';
                    } elseif ($length >= 14) {
                        $cells[$row][$col] = self::number(unpack('e', substr($data, 6, 8))[1]);
                    }
                    break;
                case 0x0207:       // the text a formula gave
                    if ($waiting !== null) {
                        $cells[$waiting[0]][$waiting[1]] = self::text($data);
                        $waiting = null;
                    }
                    break;
            }
        }

        ksort($cells);
        $rows = [];
        foreach ($cells as $row) {
            $line = array_fill(0, max(array_keys($row)) + 1, '');
            foreach ($row as $col => $value) {
                $line[$col] = $value;
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /** The workbook's table of texts. A text may run on into the next piece. */
    private static function sharedStrings(array $chunks): array
    {
        $count = self::u32($chunks[0], 4);
        $chunk = 0;
        $at = 8;
        $strings = [];

        $take = function (int $bytes) use (&$chunk, &$at, $chunks): string {
            $out = '';
            while ($bytes > 0) {
                if (! isset($chunks[$chunk])) {
                    throw new RuntimeException('The workbook ends in the middle of its texts.');
                }
                $has = strlen($chunks[$chunk]) - $at;
                if ($has <= 0) {
                    $chunk++;
                    $at = 0;

                    continue;
                }
                $n = min($bytes, $has);
                $out .= substr($chunks[$chunk], $at, $n);
                $at += $n;
                $bytes -= $n;
            }

            return $out;
        };

        for ($i = 0; $i < $count; $i++) {
            $letters = self::u16($take(2), 0);
            $flags = ord($take(1));
            $runs = ($flags & 0x08) ? self::u16($take(2), 0) : 0;
            $extra = ($flags & 0x04) ? self::u32($take(4), 0) : 0;
            $wide = (bool) ($flags & 0x01);
            $text = '';

            while ($letters > 0) {
                if (! isset($chunks[$chunk])) {
                    throw new RuntimeException('The workbook ends in the middle of its texts.');
                }
                $has = strlen($chunks[$chunk]) - $at;
                $n = min($letters, $wide ? intdiv($has, 2) : $has);

                if ($n <= 0) {
                    // the text goes on in the next piece, which says again how its letters are kept
                    $chunk++;
                    if (! isset($chunks[$chunk])) {
                        throw new RuntimeException('The workbook ends in the middle of its texts.');
                    }
                    $wide = (bool) (ord($chunks[$chunk][0]) & 0x01);
                    $at = 1;

                    continue;
                }

                $raw = substr($chunks[$chunk], $at, $wide ? $n * 2 : $n);
                $at += strlen($raw);
                $text .= mb_convert_encoding($raw, 'UTF-8', $wide ? 'UTF-16LE' : 'ISO-8859-1');
                $letters -= $n;
            }

            $take($runs * 4 + $extra);
            $strings[] = $text;
        }

        return $strings;
    }

    /** A text kept with its own length: two bytes of length, one of flags, the letters. */
    private static function text(string $data): string
    {
        if (strlen($data) < 3) {
            return '';
        }
        $letters = self::u16($data, 0);
        $wide = (bool) (ord($data[2]) & 0x01);

        return mb_convert_encoding(substr($data, 3, $wide ? $letters * 2 : $letters), 'UTF-8', $wide ? 'UTF-16LE' : 'ISO-8859-1');
    }

    private static function packed(int $rk): float|int
    {
        if ($rk & 0x02) {
            $value = $rk >> 2;
            if ($value & 0x20000000) {
                $value -= 0x40000000;       // a negative whole number
            }
        } else {
            $value = unpack('e', "\0\0\0\0".pack('V', $rk & 0xFFFFFFFC))[1];
        }

        return self::number(($rk & 0x01) ? $value / 100 : $value);
    }

    private static function number(float|int $value): float|int
    {
        return is_float($value) && floor($value) === $value && abs($value) < 1e15 ? (int) $value : $value;
    }

    private static function u16(string $data, int $at): int
    {
        return unpack('v', substr($data, $at, 2))[1];
    }

    private static function u32(string $data, int $at): int
    {
        return unpack('V', substr($data, $at, 4))[1];
    }
}
