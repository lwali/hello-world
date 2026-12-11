<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * Report 7: every receipt line of the period: who gave how much for what
 * (collection_lines, part 36). In the old system this was the same file as
 * the daily collection; here it carries the giving of each line.
 */
class DetailedCollections extends Report
{
    public const PERMISSIONS = ['ledger.view', 'receipts.view'];

    public function title(): string
    {
        return __('Detailed collections');
    }

    public function about(): string
    {
        return __('Every line of every receipt: who gave how much for which giving.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $lines = $db->select('select * from collection_lines(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);

        $table = $document->table()
            ->column(__('Receipt'))->column(__('Date'), Table::DATE)->column(__('Sabbath'), Table::DATE)
            ->column(__('Member number'))->column(__('Giver'))->column(__('Giving'))->column(__('Amount'), Table::MONEY)
            ->column(__('Pledge'))->column(__('Paid by'))->column(__('Reference'))->column(__('Status'));

        $total = 0.0;
        $voided = 0.0;
        foreach ($lines as $line) {
            $total += (float) $line->amount;
            $voided += $line->status === 'voided' ? (float) $line->amount : 0;
            $table->row([
                $line->receipt_number, $line->receipt_date, $line->report_date, $line->member_number, DailyCollection::giver($line),
                Labels::local($line->category, $line->category_local), $line->amount, $line->pledge,
                Labels::of('PAYMENT_METHOD', $line->payment_method), $line->payment_reference, DailyCollection::status($line),
            ]);
        }
        $table->total([__('Total'), '', '', '', '', '', $total, '', '', '', '']);
        if ($voided > 0) {
            $table->total([__('Of which voided'), '', '', '', '', '', $voided, '', '', '', '']);
        }

        return $document;
    }
}
