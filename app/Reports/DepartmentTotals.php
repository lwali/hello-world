<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** Report 6: each of the church's own funds with its department: start, in, out, end (department_totals, part 36). */
class DepartmentTotals extends Report
{
    public function title(): string
    {
        return __('Department totals');
    }

    public function about(): string
    {
        return __('Each of the church\'s own funds with its department: held at the start, collected, paid out and held at the end.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $data = self::json($db, 'department_totals(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);

        $table = $document->table()
            ->column(__('Department'))->column(__('Fund'))->column(__('Held at the start').' ('.$document->currency.')', Table::MONEY)
            ->column(__('Collected'), Table::MONEY)->column(__('Paid out'), Table::MONEY)
            ->column(__('Other'), Table::MONEY)->column(__('Held at the end'), Table::MONEY);

        $keys = ['held_at_start', 'collected', 'paid_out', 'other', 'held_at_end'];
        $total = array_fill_keys($keys, 0.0);
        foreach ($data['funds'] as $fund) {
            foreach ($keys as $key) {
                $total[$key] += (float) $fund[$key];
            }
            $table->row([
                $fund['department'] ?? __('The church'), Labels::local($fund['name'], $fund['name_local']),
                $fund['held_at_start'], $fund['collected'], $fund['paid_out'] ?: null, $fund['other'] ?: null, $fund['held_at_end'],
            ]);
        }
        $table->total([__('Total'), '', ...array_values($total)]);

        $document->note(__('The same figures as the Treasurer report, by Sabbath. "Other" is money moved between funds and entries made by hand.'));

        return $document;
    }
}
