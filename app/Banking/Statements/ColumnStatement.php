<?php

namespace App\Banking\Statements;

/**
 * A statement that is a table under a row of headings, which is what banks
 * and mobile money operators give out. A layout says which headings it has
 * (COLUMNS: what Ghala calls the column, and the headings it goes by) and
 * which of them must be there (REQUIRED); the columns may be in any order and
 * other columns may stand between them.
 */
abstract class ColumnStatement implements StatementFormat
{
    /** How far down the heading row is looked for. */
    private const LOOK = 60;

    /** The most lines one file may hold. */
    public const MAX_LINES = 20000;

    /** @return array<string, list<string>> */
    abstract protected function columns(): array;

    /** @return list<string> */
    abstract protected function required(): array;

    public function recognises(array $rows): bool
    {
        return $this->headings($rows) !== null;
    }

    /**
     * Where the heading row is and which column holds what.
     *
     * @return array{row: int, at: array<string, int>}|null
     */
    protected function headings(array $rows): ?array
    {
        foreach (array_slice($rows, 0, self::LOOK, true) as $number => $row) {
            $cells = array_map(Cells::heading(...), $row);
            $at = [];

            foreach ($this->columns() as $column => $names) {
                foreach ($cells as $index => $cell) {
                    if (in_array($cell, $names, true)) {
                        $at[$column] = $index;
                        break;
                    }
                }
            }

            if (array_diff($this->required(), array_keys($at)) === []) {
                return ['row' => $number, 'at' => $at];
            }
        }

        return null;
    }

    /** The cell of a row under a heading; null when the file has no such column. */
    protected function cell(array $row, array $at, string $column): mixed
    {
        return isset($at[$column]) ? ($row[$at[$column]] ?? null) : null;
    }

    protected function tooManyLines(ParsedStatement $statement): bool
    {
        if (count($statement->lines) <= self::MAX_LINES) {
            return false;
        }

        $statement->problem = __('The file has more than :count lines. Load a shorter period at a time.', ['count' => number_format(self::MAX_LINES)]);

        return true;
    }
}
