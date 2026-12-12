<?php

namespace App\Banking\Statements;

/**
 * A statement from a bank or operator whose layout Ghala does not know by
 * itself: the user has said which column is which, by the headings in the
 * file, and the church keeps that choice for the account (statement_layouts,
 * part 35).
 *
 * The columns: the date; the money in and the money out in two columns, or
 * one amount column (money out written as a negative amount, or told apart
 * by a Dr/Cr column); and, where the file has them, the description, the
 * reference, the value date and the balance after each line.
 *
 * A file that lists the newest line first is turned round. When a balance
 * column is chosen, the balances must follow each other from the first line
 * to the last, as for the layouts Ghala knows: that catches a file that was
 * changed, and a column that was chosen wrongly.
 */
class MappedStatement implements StatementFormat
{
    /** What Ghala calls each column, and what the screen calls it. */
    public const COLUMNS = [
        'date' => 'Date',
        'description' => 'Description',
        'reference' => 'Reference',
        'money_in' => 'Money in (credit)',
        'money_out' => 'Money out (debit)',
        'amount' => 'Amount, in one column',
        'dr_cr' => 'Dr or Cr, beside the amount',
        'balance' => 'Balance',
        'value_date' => 'Value date',
    ];

    /** Headings that usually mean each column, for a first guess. */
    private const USUAL = [
        'date' => ['date', 'transaction date', 'trans date', 'txn date', 'tran date', 'posting date', 'post date', 'book date', 'start date', 'completion time', 'tarehe'],
        'value_date' => ['value date', 'val date', 'end time'],
        'description' => ['description', 'narration', 'narrative', 'particulars', 'details', 'transaction details', 'remarks', 'maelezo'],
        'reference' => ['reference', 'reference number', 'reference no', 'ref', 'ref no', 'ref number', 'cheque no', 'cheque number', 'chq no', 'transaction id', 'trans id', 'receipt', 'receipt no', 'kumbukumbu'],
        'money_in' => ['credit', 'credits', 'credit amount', 'deposit', 'deposits', 'money in', 'paid in', 'cr', 'cr amount'],
        'money_out' => ['debit', 'debits', 'debit amount', 'withdrawal', 'withdrawals', 'money out', 'paid out', 'withdrawn', 'dr', 'dr amount'],
        'amount' => ['amount', 'transaction amount', 'txn amount', 'kiasi'],
        'dr_cr' => ['dr/cr', 'cr/dr', 'dr cr', 'type', 'transaction type', 'debit/credit'],
        'balance' => ['balance', 'running balance', 'running bal', 'bal', 'book balance', 'closing balance', 'available balance', 'salio'],
    ];

    /** How far down the heading row is looked for. */
    private const LOOK = 60;

    /** @param  array<string, string>  $columns  what Ghala calls the column => its heading in the file */
    public function __construct(private array $columns)
    {
        $this->columns = array_filter(array_map(fn ($heading) => Cells::heading($heading), array_intersect_key($columns, self::COLUMNS)), fn ($heading) => $heading !== '');
    }

    public function key(): string
    {
        return 'mapped';
    }

    public function name(): string
    {
        return 'Another layout, with the columns you chose';
    }

    /** Is the choice enough to read a statement? Returns what is missing, in the user's language, or null. */
    public function incomplete(): ?string
    {
        if (! isset($this->columns['date'])) {
            return __('Choose the column that holds the date.');
        }
        if (! isset($this->columns['amount']) && ! (isset($this->columns['money_in']) && isset($this->columns['money_out']))) {
            return __('Choose the columns that hold the money in and the money out, or the one column that holds the amount.');
        }
        if (count(array_unique($this->columns)) < count($this->columns)) {
            return __('The same column is chosen twice.');
        }

        return null;
    }

    public function recognises(array $rows): bool
    {
        return $this->incomplete() === null && $this->headingRow($rows) !== null;
    }

    /** The first row that has every chosen heading; null when the file has no such row. */
    private function headingRow(array $rows): ?int
    {
        foreach (array_slice($rows, 0, self::LOOK, true) as $number => $row) {
            if (array_diff($this->columns, array_map(Cells::heading(...), $row)) === []) {
                return $number;
            }
        }

        return null;
    }

    public function read(array $rows): ParsedStatement
    {
        $statement = new ParsedStatement($this->key(), $this->name());

        if (($statement->problem = $this->incomplete()) !== null) {
            return $statement;
        }

        $headingRow = $this->headingRow($rows);

        if ($headingRow === null) {
            $statement->problem = __('The file does not have the headings that were chosen.');

            return $statement;
        }

        $headings = array_map(Cells::heading(...), $rows[$headingRow]);
        $at = array_map(fn ($heading) => array_search($heading, $headings, true), $this->columns);
        $cell = fn (array $row, string $column) => isset($at[$column]) ? ($row[$at[$column]] ?? null) : null;
        $opening = null;

        foreach (array_slice($rows, $headingRow + 1, null, true) as $number => $row) {
            $date = Cells::date($cell($row, 'date'));

            if ($date === null) {
                continue;      // an empty row, a sub-heading, or the totals under the table
            }

            if (isset($at['amount'])) {
                $amount = Cells::amount($cell($row, 'amount'));
                $side = strtolower(Cells::text($cell($row, 'dr_cr')));

                if ($amount !== null && $side !== '') {
                    $amount = str_starts_with($side, 'd') || str_starts_with($side, 'w') ? -abs($amount) : abs($amount);
                }
            } else {
                $in = Cells::amount($cell($row, 'money_in'));
                $out = Cells::amount($cell($row, 'money_out'));
                $amount = $in === null || $out === null ? null : round(abs($in) - abs($out), 2);
            }

            $balance = isset($at['balance']) ? Cells::amount($cell($row, 'balance')) : null;

            if ($amount === null || (isset($at['balance']) && $balance === null)) {
                $statement->problem = __('Row :row has an amount that is not a number. Check the columns chosen.', ['row' => $number + 1]);

                return $statement;
            }

            if ($amount == 0) {
                if ($statement->lines === []) {
                    $opening = $balance;       // a row that only carries the opening balance
                }

                continue;
            }

            $statement->lines[] = [
                'date' => $date,
                'value_date' => Cells::date($cell($row, 'value_date')),
                'description' => Cells::text($cell($row, 'description')) ?: null,
                'reference' => Cells::text($cell($row, 'reference')) ?: null,
                'amount' => $amount,
                'balance' => $balance,
            ];

            if (count($statement->lines) > ColumnStatement::MAX_LINES) {
                $statement->problem = __('The file has more than :count lines. Load a shorter period at a time.', ['count' => number_format(ColumnStatement::MAX_LINES)]);

                return $statement;
            }
        }

        if ($statement->lines === []) {
            $statement->problem = __('No lines were found under the headings. Check the column chosen for the date.');

            return $statement;
        }

        // newest first in the file: turn it round
        $last = count($statement->lines) - 1;
        if ($statement->lines[0]['date'] > $statement->lines[$last]['date']
            || ($statement->lines[0]['date'] === $statement->lines[$last]['date'] && $statement->firstBreak() !== null)) {
            $statement->lines = array_reverse($statement->lines);
            $opening = null;
        }

        $first = $statement->lines[0];
        $break = $statement->firstBreak();

        if ($break === null && $opening !== null && abs($opening + $first['amount'] - $first['balance']) > 0.005) {
            $break = 1;
        }
        if ($break !== null) {
            $line = $statement->lines[$break - 1];
            $statement->problem = __('The balance on the line of :date (:reference) does not follow from the line before it. Check the columns chosen for the money in, the money out and the balance; if they are right, a row of the file was removed, changed or sorted.', [
                'date' => $line['date'], 'reference' => $line['reference'] ?? $line['description'] ?? '',
            ]);

            return $statement;
        }

        $statement->openingBalance = $opening;
        $statement->settle();

        return $statement;
    }

    /**
     * The row that looks like the headings of the table: the row above the
     * first row that has a date and a number. Counted from 0; null when the
     * file has no such row.
     */
    public static function guessHeadingRow(array $rows): ?int
    {
        $texts = fn (array $row) => count(array_filter($row, fn ($cell) => is_string($cell) && trim($cell) !== '' && ! is_numeric(str_replace(',', '', trim($cell))) && ! self::writtenDate($cell)));
        $look = array_slice($rows, 0, self::LOOK, true);

        // the row above the first row that has a written date and a number
        foreach ($look as $number => $row) {
            $hasDate = $hasNumber = false;

            foreach ($row as $cell) {
                $hasDate = $hasDate || self::writtenDate($cell);
                $hasNumber = $hasNumber || is_int($cell) || is_float($cell) || (is_string($cell) && is_numeric(str_replace(',', '', trim($cell))));
            }

            if ($hasDate && $hasNumber) {
                for ($above = $number - 1; $above >= 0; $above--) {
                    if ($texts($rows[$above]) >= 3) {
                        return $above;
                    }
                }

                return null;
            }
        }

        // dates kept as Excel's numbers: the first row of three or more texts with numbers under it
        foreach ($look as $number => $row) {
            $under = $rows[$number + 1] ?? [];

            if ($texts($row) >= 3 && array_filter($under, fn ($cell) => is_int($cell) || is_float($cell)) !== []) {
                return $number;
            }
        }

        return null;
    }

    /** A date as a person or a spreadsheet writes it, not a bare number. */
    private static function writtenDate(mixed $cell): bool
    {
        return $cell instanceof \DateTimeInterface
            || (is_string($cell) && ! is_numeric(trim($cell)) && Cells::date($cell) !== null);
    }

    /**
     * The headings of a row, as the screen offers them.
     *
     * @return list<string>
     */
    public static function headingsOf(array $rows, int $row): array
    {
        return array_values(array_unique(array_filter(array_map(Cells::text(...), $rows[$row] ?? []), fn ($text) => $text !== '')));
    }

    /**
     * A first guess of which heading is which column.
     *
     * @param  list<string>  $headings
     * @return array<string, string>
     */
    public static function suggest(array $headings): array
    {
        $columns = [];

        foreach (self::USUAL as $column => $usual) {
            foreach ($headings as $heading) {
                if (in_array(Cells::heading($heading), $usual, true) && ! in_array($heading, $columns, true)) {
                    $columns[$column] = $heading;
                    break;
                }
            }
        }

        // two columns of money, or one: not both
        if (isset($columns['money_in'], $columns['money_out'])) {
            unset($columns['amount'], $columns['dr_cr']);
        } else {
            unset($columns['money_in'], $columns['money_out']);
        }

        return $columns;
    }
}
