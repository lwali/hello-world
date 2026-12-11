<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * Report 3: every receipt of the period, one line each, with the totals per
 * drawer or account first (collection_receipts, part 36). Unlike the old
 * report it shows the payment reference and whether the receipt was voided.
 */
class DailyCollection extends Report
{
    public const PERMISSIONS = ['ledger.view', 'receipts.view'];

    public function title(): string
    {
        return __('Daily collection');
    }

    public function about(): string
    {
        return __('Every receipt of the period, one line each, with the totals per drawer or account.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $receipts = $db->select('select * from collection_receipts(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);

        $channels = [];
        foreach ($receipts as $r) {
            $channels[$r->money_account] ??= ['kind' => $r->money_account_kind, 'receipts' => 0, 'issued' => 0.0, 'voided' => 0.0];
            $channels[$r->money_account]['receipts']++;
            $channels[$r->money_account]['issued'] += (float) $r->total_amount;
            $channels[$r->money_account]['voided'] += $r->status === 'voided' ? (float) $r->total_amount : 0;
        }

        $table = $document->table(__('Totals per drawer or account'))
            ->column(__('Account'))->column(__('Kind'))->column(__('Receipts'), Table::NUMBER)
            ->column(__('Issued').' ('.$document->currency.')', Table::MONEY)->column(__('Voided'), Table::MONEY)->column(__('Standing'), Table::MONEY);
        foreach ($channels as $name => $c) {
            $table->row([$name, Labels::of('MONEY_ACCOUNT_KIND', $c['kind']), $c['receipts'], $c['issued'], $c['voided'] ?: null, $c['issued'] - $c['voided']]);
        }
        $issued = array_sum(array_column($channels, 'issued'));
        $voided = array_sum(array_column($channels, 'voided'));
        $table->total([__('Total'), '', count($receipts), $issued, $voided ?: null, $issued - $voided]);

        $table = $document->table(__('Receipts'))
            ->column(__('Receipt'))->column(__('Date'), Table::DATE)->column(__('Sabbath'), Table::DATE)
            ->column(__('Member number'))->column(__('Giver'))->column(__('Amount'), Table::MONEY)
            ->column(__('Paid by'))->column(__('Reference'))->column(__('Received in'))->column(__('Teller'))->column(__('Status'));
        foreach ($receipts as $r) {
            $table->row([
                $r->receipt_number, $r->receipt_date, $r->report_date, $r->member_number, self::giver($r), $r->total_amount,
                Labels::of('PAYMENT_METHOD', $r->payment_method), $r->payment_reference, $r->money_account, $r->teller, self::status($r),
            ]);
        }
        $table->total([__('Total'), '', '', '', trans_choice(':count receipt|:count receipts', count($receipts), ['count' => count($receipts)]), $issued, '', '', '', '', '']);

        if ($voided > 0) {
            $document->note(__('A voided receipt stays in the list of the Sabbath it was reported on; its amount is in "Issued" and in "Voided".'));
        }

        return $document;
    }

    public static function giver(object $receipt): string
    {
        return (string) ($receipt->giver ?: ($receipt->payer_type === 'anonymous' ? __('No name (loose offering)') : ''));
    }

    public static function status(object $receipt): string
    {
        return $receipt->status === 'voided' && $receipt->void_report_date
            ? __('Voided, reported :date', ['date' => Labels::day($receipt->void_report_date, 'j M')])
            : (string) Labels::of('RECEIPT_STATUS', $receipt->status);
    }
}
