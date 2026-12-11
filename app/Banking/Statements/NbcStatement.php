<?php

namespace App\Banking\Statements;

/**
 * NBC's account statement as the bank gives it in Excel.
 *
 * A few rows at the top name the account ("Account Number:", "Period:" ...),
 * then a table headed Date, Description, Reference, Value Date, Debit,
 * Credit, Balance, oldest first, starting with an OPENING BALANCE row. Rows
 * under the table (totals) are not lines. Columns the church added to its
 * copy (a month, a note) are passed over.
 *
 * The balances must follow each other from the first line to the last: a
 * file in which a row was removed, changed or sorted is refused.
 */
class NbcStatement extends ColumnStatement
{
    public function key(): string
    {
        return 'nbc';
    }

    public function name(): string
    {
        return 'NBC bank statement';
    }

    protected function columns(): array
    {
        return [
            'date' => ['date', 'transaction date', 'trans date', 'txn date', 'posting date'],
            'value_date' => ['value date'],
            'description' => ['description', 'narration', 'particulars', 'details'],
            'reference' => ['reference', 'reference number', 'reference no', 'ref', 'ref no'],
            'debit' => ['debit', 'debit amount', 'withdrawal', 'withdrawals', 'dr'],
            'credit' => ['credit', 'credit amount', 'deposit', 'deposits', 'cr'],
            'balance' => ['balance', 'running balance', 'book balance'],
        ];
    }

    protected function required(): array
    {
        return ['date', 'description', 'debit', 'credit', 'balance'];
    }

    public function read(array $rows): ParsedStatement
    {
        $statement = new ParsedStatement($this->key(), $this->name());
        $found = $this->headings($rows);

        if ($found === null) {
            $statement->problem = __('The file has no row of headings with Date, Description, Debit, Credit and Balance.');

            return $statement;
        }

        $at = $found['at'];
        $this->top(array_slice($rows, 0, $found['row']), $statement);
        $opening = null;

        foreach (array_slice($rows, $found['row'] + 1, null, true) as $number => $row) {
            $date = Cells::date($this->cell($row, $at, 'date'));

            if ($date === null) {
                continue;      // an empty row, or the totals under the table
            }

            $debit = Cells::amount($this->cell($row, $at, 'debit'));
            $credit = Cells::amount($this->cell($row, $at, 'credit'));
            $balance = Cells::amount($this->cell($row, $at, 'balance'));

            if ($debit === null || $credit === null || $balance === null) {
                $statement->problem = __('Row :row has an amount that is not a number.', ['row' => $number + 1]);

                return $statement;
            }

            $amount = round($credit - $debit, 2);

            if ($amount == 0) {
                if ($statement->lines === []) {
                    $opening = $balance;       // the OPENING BALANCE row
                }

                continue;
            }

            $statement->lines[] = [
                'date' => $date,
                'value_date' => Cells::date($this->cell($row, $at, 'value_date')),
                'description' => Cells::text($this->cell($row, $at, 'description')) ?: null,
                'reference' => Cells::text($this->cell($row, $at, 'reference')) ?: null,
                'amount' => $amount,
                'balance' => $balance,
            ];
        }

        if ($statement->lines === []) {
            $statement->problem = __('The statement has no lines.');

            return $statement;
        }
        if ($this->tooManyLines($statement)) {
            return $statement;
        }

        $first = $statement->lines[0];
        $break = $statement->firstBreak();

        if ($break === null && $opening !== null && abs($opening + $first['amount'] - $first['balance']) > 0.005) {
            $break = 1;
        }
        if ($break !== null) {
            $line = $statement->lines[$break - 1];
            $statement->problem = __('The balance on the line of :date (:reference) does not follow from the line before it. A row may have been removed, changed or sorted: download the statement from the bank again.', [
                'date' => $line['date'], 'reference' => $line['reference'] ?? $line['description'] ?? '',
            ]);

            return $statement;
        }

        $statement->openingBalance = $opening;
        $statement->settle();

        return $statement;
    }

    /** The rows above the table: the account number and the period. */
    private function top(array $rows, ParsedStatement $statement): void
    {
        foreach ($rows as $row) {
            $cells = array_values(array_filter(array_map(Cells::text(...), $row), fn ($cell) => $cell !== ''));
            $label = Cells::heading($cells[0] ?? '');
            $value = $cells[1] ?? '';

            if (in_array($label, ['account number', 'account no', 'a/c no', 'account'], true)) {
                $statement->accountNumber = $value ?: null;
            }
            if ($label === 'period' && preg_match('/^(\S+)\s+(?:to|-)\s+(\S+)$/i', $value, $m)) {
                $statement->periodFrom = Cells::date($m[1]);
                $statement->periodTo = Cells::date($m[2]);
            }
        }
    }
}
