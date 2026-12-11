<?php

namespace App\Banking\Statements;

use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Reads a statement file a bank or mobile money operator gave: finds out what
 * kind of file it is (.xlsx, the older .xls, or CSV) by what is in it, takes
 * its cells, and hands them to the layout that knows them. A file in no
 * layout Ghala knows is read by the columns the user chose (MappedStatement).
 *
 * Only the reading is done here. Which lines are new, whether they add up and
 * what they match is the database's work (load_statement, part 34).
 */
class StatementReader
{
    /** The layouts Ghala knows. Add a new bank or operator here. */
    public const FORMATS = [
        MpesaStatement::class,
        NbcStatement::class,
    ];

    /** @return array<string, string> key => name, for the screen's list */
    public static function formats(): array
    {
        $formats = [];
        foreach (self::FORMATS as $class) {
            $format = new $class;
            $formats[$format->key()] = $format->name();
        }

        return $formats;
    }

    /**
     * @param  array<string, string>|null  $columns  for a layout Ghala does not know: which heading is which column
     *                                               (MappedStatement::COLUMNS); null when the user has not said
     */
    public static function read(string $path, ?array $columns = null): ParsedStatement
    {
        return self::fromRows(self::rows($path), $columns);
    }

    /** @param  list<list<mixed>>  $rows */
    public static function fromRows(array $rows, ?array $columns = null): ParsedStatement
    {
        if ($rows === []) {
            return ParsedStatement::unreadable(__('The file is empty.'));
        }

        foreach (self::FORMATS as $class) {
            $layout = new $class;

            if ($layout->recognises($rows)) {
                return $layout->read($rows);
            }
        }

        // not a layout Ghala knows by itself: the columns the user chose
        $statement = $columns === null
            ? ParsedStatement::unreadable(__('Ghala does not know the layout of this file by itself. Say which column is which.'))
            : (new MappedStatement($columns))->read($rows);
        $statement->needsColumns = true;

        return $statement;
    }

    /**
     * The cells of the first sheet that has any, row by row.
     *
     * @return list<list<mixed>>
     */
    public static function rows(string $path): array
    {
        $start = (string) file_get_contents($path, false, null, 0, 8);

        if (str_starts_with($start, "\xD0\xCF\x11\xE0")) {
            foreach (XlsReader::sheets($path) as $rows) {
                if ($rows !== []) {
                    return $rows;
                }
            }

            return [];
        }

        $reader = str_starts_with($start, 'PK') ? new XlsxReader : new CsvReader;
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();

                    if (count($rows) > ColumnStatement::MAX_LINES + 200) {
                        break;
                    }
                }
                if ($rows !== []) {
                    return $rows;
                }
            }
        } finally {
            $reader->close();
        }

        return [];
    }
}
