<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * The teller's own daily collection: the receipts the person asking issued
 * themselves, by the date received (teller_collection_lines, part 58). It needs
 * no right to read the books, shows nothing of another teller's work, and
 * opens on today. How it was paid first (what should be in the drawer and
 * what went to mobile money or the bank), then each giving, then every
 * receipt with its whole amount (the givings inside a receipt are not listed).
 */
class MyCollection extends Report
{
    public const PERMISSIONS = ['receipts.create'];

    public const DAILY = true;

    public function title(): string
    {
        return __('My daily collection');
    }

    public function about(): string
    {
        return __('The receipts you issued yourself on a day: how they were paid, the total of each giving, and every receipt.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $lines = $db->select('select * from teller_collection_lines(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);

        $teller = $db->scalar('select full_name from users where id = current_app_user_id()');
        if ($teller) {
            $document->line(__('Teller: :name', ['name' => $teller]));
        }

        // a voided receipt is not in this report at all: it is the list of what stands
        $lines = array_values(array_filter($lines, fn ($line) => $line->status !== 'voided'));

        $methods = [];
        $givings = [];
        $receipts = [];
        foreach ($lines as $line) {
            $amount = (float) $line->amount;

            $methods[$line->payment_method] ??= ['receipts' => [], 'amount' => 0.0];
            $methods[$line->payment_method]['receipts'][$line->receipt_id] = true;
            $methods[$line->payment_method]['amount'] += $amount;

            $givings[$line->category_code] ??= ['name' => Labels::local($line->category, $line->category_local), 'amount' => 0.0];
            $givings[$line->category_code]['amount'] += $amount;

            $receipts[$line->receipt_id] = true;
        }
        $issued = array_sum(array_column($methods, 'amount'));
        $money = ' ('.$document->currency.')';

        // cash first, then the others in the order the desk offers them
        $table = $document->table(__('How it was paid'))
            ->column(__('Paid by'))->column(__('Receipts'), Table::NUMBER)->column(__('Amount').$money, Table::MONEY);
        foreach (array_intersect(array_keys(Labels::PAYMENT_METHOD), array_keys($methods)) as $method) {
            $m = $methods[$method];
            $table->row([Labels::of('PAYMENT_METHOD', $method), count($m['receipts']), $m['amount']]);
        }
        $table->total([__('Total'), count($receipts), $issued]);

        $table = $document->table(__('By giving'))
            ->column(__('Giving'))->column(__('Amount').$money, Table::MONEY);
        foreach ($givings as $g) {
            $table->row([$g['name'], $g['amount']]);
        }
        $table->total([__('Total'), $issued]);

        // one row a receipt with its whole amount, to tick against the envelopes and the cash
        $totals = [];
        foreach ($lines as $line) {
            $totals[$line->receipt_id] ??= ['line' => $line, 'amount' => 0.0];
            $totals[$line->receipt_id]['amount'] += (float) $line->amount;
        }
        $table = $document->table(__('Receipts'))
            ->column(__('Receipt'))->column(__('Date'), Table::DATE)->column(__('Member number'))->column(__('Giver'))
            ->column(__('Amount'), Table::MONEY)
            ->column(__('Paid by'))->column(__('Reference'))->column(__('Received in'))->column(__('Status'));
        foreach ($totals as ['line' => $line, 'amount' => $amount]) {
            $table->row([
                $line->receipt_number, $line->receipt_date, $line->member_number, DailyCollection::giver($line), $amount,
                Labels::of('PAYMENT_METHOD', $line->payment_method), $line->payment_reference,
                $line->money_account, DailyCollection::status($line),
            ]);
        }
        $table->total([__('Total'), '', '', trans_choice(':count receipt|:count receipts', count($receipts), ['count' => count($receipts)]), $issued, '', '', '', '']);

        $document->note(__('This report goes by the date received and holds only the receipts you issued yourself. The church\'s reports go by Sabbath.'));
        $document->note(__('Voided receipts are left out of this report.'));

        return $document;
    }
}
