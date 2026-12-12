<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * Report 4, the Treasurer report (Taarifa ya Mhazini) in full: each fund by
 * Sabbath with what it held, collected, paid out and holds (treasurer_report,
 * part 31), then the expenses of the period, the remittances to the
 * conference and what is still owed to it (treasurer_report_details, part 36).
 */
class TreasurerFull extends Report
{
    public function title(): string
    {
        return __('Treasurer report');
    }

    public function about(): string
    {
        return __('Each fund by Sabbath: held at the start, collected, paid out, held at the end; then the expenses, the remittances and what is owed to the conference.');
    }

    /** The figures both the screen and the files are built from. */
    public static function figures(ConnectionInterface $db, string $from, string $to): array
    {
        $report = self::json($db, 'treasurer_report(?, ?)', [$from, $to]);
        $details = self::json($db, 'treasurer_report_details(?, ?)', [$from, $to]);

        // a fund with nothing at all in the period is left out
        $funds = collect($report['funds'])->filter(fn ($f) => $f['held_at_start'] != 0 || $f['held_at_end'] != 0 || $f['collected'] != 0
            || $f['paid_out'] != 0 || $f['other'] != 0 || $f['by_sabbath'] !== [])->values();

        $sum = function ($rows) use ($report) {
            $total = ['held_at_start' => 0.0, 'collected' => 0.0, 'paid_out' => 0.0, 'other' => 0.0, 'held_at_end' => 0.0, 'by_sabbath' => []];
            foreach ($rows as $row) {
                foreach (['held_at_start', 'collected', 'paid_out', 'other', 'held_at_end'] as $key) {
                    $total[$key] += (float) $row[$key];
                }
                foreach ($report['sabbaths'] as $sabbath) {
                    $total['by_sabbath'][$sabbath] = ($total['by_sabbath'][$sabbath] ?? 0) + (float) ($row['by_sabbath'][$sabbath] ?? 0);
                }
            }

            return $total;
        };
        $conference = $funds->where('fund_class', 'conference')->values();
        $church = $funds->where('fund_class', '<>', 'conference')->values();

        return [
            'sabbaths' => $report['sabbaths'],
            'closedThrough' => $report['closed_through'],
            'sections' => [
                ['title' => __('A. Held for the conference'), 'key' => 'a', 'funds' => $conference, 'total' => $sum($conference)],
                ['title' => __('B. The church\'s own funds'), 'key' => 'b', 'funds' => $church, 'total' => $sum($church)],
            ],
            'all' => $sum($funds),
            'expenses' => $details['expenses'],
            'expensesTotal' => array_sum(array_column($details['expenses'], 'amount')),
            'remittances' => $details['remittances'],
            'remittancesTotal' => array_sum(array_column($details['remittances'], 'amount')),
            'owed' => $conference->filter(fn ($f) => $f['held_at_end'] != 0)->values(),
        ];
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $data = self::figures($db, $from, $to);
        $document = $this->start($db, $from, $to);
        $sabbaths = $data['sabbaths'];

        $table = $document->table(__('Funds'), self::openNote($sabbaths, $data['closedThrough']))
            ->column(__('Fund'))->column(__('Held at the start'), Table::MONEY);
        foreach ($sabbaths as $sabbath) {
            $table->column(self::sabbath($sabbath, $data['closedThrough']), Table::MONEY);
        }
        $table->column(__('Collected'), Table::MONEY)->column(__('Paid out or remitted'), Table::MONEY)
            ->column(__('Other'), Table::MONEY)->column(__('Held at the end'), Table::MONEY);

        $line = fn (string $name, array $f) => [
            $name, $f['held_at_start'],
            ...array_map(fn ($s) => $f['by_sabbath'][$s] ?? null, $sabbaths),
            $f['collected'], $f['paid_out'] ?: null, $f['other'] ?: null, $f['held_at_end'],
        ];
        foreach ($data['sections'] as $section) {
            $table->section($section['title']);
            foreach ($section['funds'] as $fund) {
                $table->row($line(Labels::local($fund['name'], $fund['name_local']), $fund));
            }
            $table->total($line(__('Total :letter', ['letter' => strtoupper($section['key'])]), $section['total']));
        }
        $table->total($line(__('Total A + B'), $data['all']));

        $table = $document->table(__('Expenses'))
            ->column(__('Expense account'))->column(__('Fund'))->column(__('Amount').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['expenses'] as $expense) {
            $table->row([
                $expense['account_code'].' '.Labels::local(__($expense['account']), $expense['account_local']),
                Labels::local($expense['fund'], $expense['fund_local']), $expense['amount'],
            ]);
        }
        $table->total([__('Total'), '', $data['expensesTotal']]);

        $table = $document->table(__('Remittances to the conference'))
            ->column(__('Voucher'))->column(__('Date'), Table::DATE)->column(__('Reference'))
            ->column(__('For the period'))->column(__('Amount').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['remittances'] as $remittance) {
            $table->row([
                $remittance['voucher_number'].($remittance['is_void'] ? ' ('.__('Voided').')' : ''), $remittance['date'], $remittance['reference'],
                $remittance['period_start'] ? __(':from to :to', ['from' => Labels::day($remittance['period_start']), 'to' => Labels::day($remittance['period_end'])]) : '',
                $remittance['amount'],
            ]);
        }
        $table->total([__('Total'), '', '', '', $data['remittancesTotal']]);

        $table = $document->table(__('Owed to the conference at the end'))
            ->column(__('Fund'))->column(__('Amount').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['owed'] as $fund) {
            $table->row([Labels::local($fund['name'], $fund['name_local']), $fund['held_at_end']]);
        }
        $table->total([__('Total'), $data['sections'][0]['total']['held_at_end']]);

        $document->note(__('By Sabbath: money received from Sunday to Friday is reported on the coming Sabbath, and a void on the Sabbath it is approved.'));
        $document->note(__('Held at the end of A is what is owed to the conference. "Other" is money moved between funds and entries made by hand. Opening balances signed off in the period count as held at the start.'));

        return $document;
    }
}
