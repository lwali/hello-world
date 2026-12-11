<?php

namespace App\Banking\Statements;

/**
 * The M-Pesa statement of a till or paybill number, as Vodacom's business
 * portal gives it in Excel.
 *
 * One table from the first row: START_DATE, END_TIME, SHORTCODE,
 * BUSINESS_NAME, PAID_IN, PAID_OUT, DETAILS, AVAILABLE_BALANCE,
 * RUNNING_BALANCE, RECEIPT ... The M-Pesa transaction code is in RECEIPT and
 * is the reference a receipt carries. The balance after each line is
 * RUNNING_BALANCE.
 *
 * Two lines of one moment (a settlement to the bank and its charge share a
 * time and a code) may stand in either order in the file; they are put in
 * the order in which the balances follow each other. As with a bank
 * statement, a file whose balances then do not follow from the first line to
 * the last is refused.
 */
class MpesaStatement extends ColumnStatement
{
    public function key(): string
    {
        return 'mpesa';
    }

    public function name(): string
    {
        return 'M-Pesa statement (till or paybill)';
    }

    protected function columns(): array
    {
        return [
            'date' => ['start date', 'start time', 'completion time', 'initiation time'],
            'value_date' => ['end time', 'end date'],
            'shortcode' => ['shortcode', 'short code'],
            'paid_in' => ['paid in'],
            'paid_out' => ['paid out', 'withdrawn'],
            'description' => ['details'],
            'balance' => ['running balance', 'balance'],
            'reference' => ['receipt', 'receipt no', 'receipt number'],
        ];
    }

    protected function required(): array
    {
        return ['date', 'paid_in', 'paid_out', 'description', 'reference'];
    }

    public function read(array $rows): ParsedStatement
    {
        $statement = new ParsedStatement($this->key(), $this->name());
        $found = $this->headings($rows);

        if ($found === null) {
            $statement->problem = __('The file has no row of headings with START_DATE, PAID_IN, PAID_OUT, DETAILS and RECEIPT.');

            return $statement;
        }

        $at = $found['at'];
        $lines = [];

        foreach (array_slice($rows, $found['row'] + 1, null, true) as $number => $row) {
            $moment = $this->cell($row, $at, 'date');
            $date = Cells::date($moment);

            if ($date === null) {
                continue;
            }

            $in = Cells::amount($this->cell($row, $at, 'paid_in'));
            $out = Cells::amount($this->cell($row, $at, 'paid_out'));
            $balance = isset($at['balance']) ? Cells::amount($this->cell($row, $at, 'balance')) : null;

            if ($in === null || $out === null || (isset($at['balance']) && $balance === null)) {
                $statement->problem = __('Row :row has an amount that is not a number.', ['row' => $number + 1]);

                return $statement;
            }

            $amount = round(abs($in) - abs($out), 2);

            if ($amount == 0) {
                continue;
            }

            $statement->accountNumber ??= Cells::text($this->cell($row, $at, 'shortcode')) ?: null;
            $lines[] = [
                'moment' => Cells::text($moment),
                'date' => $date,
                'value_date' => Cells::date($this->cell($row, $at, 'value_date')),
                'description' => Cells::text($this->cell($row, $at, 'description')) ?: null,
                'reference' => Cells::text($this->cell($row, $at, 'reference')) ?: null,
                'amount' => $amount,
                'balance' => $balance,
            ];
        }

        if ($lines === []) {
            $statement->problem = __('The statement has no lines.');

            return $statement;
        }

        // newest first in the file: turn it round
        if ($lines[0]['date'] > $lines[count($lines) - 1]['date']) {
            $lines = array_reverse($lines);
        }

        $statement->lines = array_map(fn ($line) => array_diff_key($line, ['moment' => 0]), $this->inOrder($lines));

        if ($this->tooManyLines($statement)) {
            return $statement;
        }

        if (($break = $statement->firstBreak()) !== null) {
            $line = $statement->lines[$break - 1];
            $statement->problem = __('The balance on the line of :date (:reference) does not follow from the line before it. A row may have been removed, changed or sorted: download the statement from the bank again.', [
                'date' => $line['date'], 'reference' => $line['reference'] ?? $line['description'] ?? '',
            ]);

            return $statement;
        }

        $statement->settle();

        return $statement;
    }

    /** Lines of the same moment, put in the order in which their balances follow each other. */
    private function inOrder(array $lines): array
    {
        $out = [];
        $before = null;

        for ($i = 0, $n = count($lines); $i < $n; $i = $j) {
            for ($j = $i + 1; $j < $n && $lines[$j]['moment'] === $lines[$i]['moment']; $j++);

            $group = array_slice($lines, $i, $j - $i);

            if (count($group) > 1 && count($group) <= 6 && $group[0]['balance'] !== null) {
                $group = $this->chained($group, $before) ?? $group;
            }

            array_push($out, ...$group);
            $before = $group[count($group) - 1]['balance'];
        }

        return $out;
    }

    /** An order of the group in which each balance follows from the one before; null when there is none. */
    private function chained(array $group, ?float $before): ?array
    {
        if ($group === []) {
            return [];
        }

        foreach ($group as $index => $line) {
            if ($before !== null && abs($before + $line['amount'] - $line['balance']) > 0.005) {
                continue;
            }

            $rest = $group;
            unset($rest[$index]);
            $tail = $this->chained(array_values($rest), $line['balance']);

            if ($tail !== null) {
                return [$line, ...$tail];
            }
        }

        return null;
    }
}
