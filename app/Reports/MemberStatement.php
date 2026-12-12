<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * Report 10: one person's giving for a period, line by line, with the totals
 * per giving and their pledges. The figures are member_statement's (part 13),
 * the same document the member will see in the member app.
 */
final class MemberStatement
{
    public static function figures(ConnectionInterface $db, string $personId, string $from, string $to, bool $byActualDate): array
    {
        return json_decode((string) $db->scalar('select member_statement(?, ?, ?, ?)', [$personId, $from, $to, $byActualDate]), true);
    }

    public static function document(array $data): Document
    {
        $header = $data['header'];
        $document = new Document(
            __('Giving statement'),
            (string) $header['church'],
            __(':from to :to', ['from' => Labels::date($header['period_from']), 'to' => Labels::date($header['period_to'])]),
            (string) $header['currency'],
        );
        $document->line($header['name'].($header['member_number'] ? ' · '.__('Member no. :number', ['number' => $header['member_number']]) : ''));
        $document->line($header['basis'] === 'sabbath'
            ? __('By Sabbath: money received from Sunday to Friday is on the statement of the coming Sabbath.')
            : __('By the actual date of each receipt.'));

        $table = $document->table(__('Receipts'))
            ->column(__('Receipt'))->column(__('Date'), Table::DATE)->column(__('Sabbath'), Table::DATE)
            ->column(__('Giving'))->column(__('Paid by'))->column(__('Reference'))->column(__('Amount').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['receipts'] as $receipt) {
            foreach ($receipt['lines'] as $n => $line) {
                $table->row([
                    $n === 0 ? $receipt['receipt_number'].($receipt['void_pending'] ? ' *' : '') : '',
                    $n === 0 ? $receipt['receipt_date'] : null, $n === 0 ? $receipt['sabbath'] : null,
                    Labels::local($line['category'], $line['category_local']).($line['pledge'] ? ' ('.$line['pledge'].')' : ''),
                    $n === 0 ? Labels::of('PAYMENT_METHOD', $receipt['payment_method']) : '',
                    $n === 0 ? $receipt['payment_reference'] : '', $line['amount'],
                ]);
            }
        }
        $table->total([trans_choice(':count receipt|:count receipts', $data['total']['receipts'], ['count' => $data['total']['receipts']]), '', '', '', '', '', $data['total']['amount']]);
        if (collect($data['receipts'])->contains('void_pending', true)) {
            $table->note = __('* A void has been asked for this receipt and is waiting for approval.');
        }

        $table = $document->table(__('Totals per giving'))
            ->column(__('Giving'))->column(__('Receipts'), Table::NUMBER)->column(__('Amount').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['by_category'] as $category) {
            $table->row([Labels::local($category['category'], $category['category_local']), $category['receipts'], $category['total']]);
        }
        $table->total([__('Total'), $data['total']['receipts'], $data['total']['amount']]);

        if ($data['pledges'] !== []) {
            $table = $document->table(__('Pledges'))
                ->column(__('Pledge'))->column(__('Pledged on'), Table::DATE)->column(__('Pledged'), Table::MONEY)
                ->column(__('Paid in this period'), Table::MONEY)->column(__('Paid so far'), Table::MONEY)->column(__('Still to pay'), Table::MONEY);
            foreach ($data['pledges'] as $pledge) {
                $table->row([
                    $pledge['campaign'], $pledge['pledge_date'], $pledge['pledged'], $pledge['paid_in_period'],
                    $pledge['paid_to_period_end'], max(0, (float) $pledge['outstanding_at_period_end']),
                ]);
            }
        }

        $document->note(__('Only giving in this person\'s own name is on the statement. A voided receipt is not on it.'));

        return $document;
    }
}
