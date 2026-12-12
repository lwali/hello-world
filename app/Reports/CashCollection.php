<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** Report 2: cash against mobile money, bank and cheque, per Sabbath and per account (cash_collection_summary, part 36). */
class CashCollection extends Report
{
    public function title(): string
    {
        return __('Cash collection summary');
    }

    public function about(): string
    {
        return __('How the money came in on each Sabbath: cash, mobile money, bank or cheque, and which drawer or account received it.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $data = self::json($db, 'cash_collection_summary(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);

        // cash first, then the others in the order the desk offers them
        $methods = array_values(array_intersect(array_keys(Labels::PAYMENT_METHOD), $data['methods']));
        $sabbaths = array_column($data['sabbaths'], 'sabbath');

        $table = $document->table(__('By Sabbath'), self::openNote($sabbaths, $data['closed_through']))->column(__('Sabbath'));
        foreach ($methods as $method) {
            $table->column(Labels::of('PAYMENT_METHOD', $method), Table::MONEY);
        }
        $table->column(__('Total').' ('.$document->currency.')', Table::MONEY);

        $totals = array_fill_keys($methods, 0.0);
        foreach ($data['sabbaths'] as $row) {
            $cells = [self::sabbath($row['sabbath'], $data['closed_through']).' '.substr($row['sabbath'], 0, 4)];
            foreach ($methods as $method) {
                $cells[] = $row['methods'][$method] ?? null;
                $totals[$method] += (float) ($row['methods'][$method] ?? 0);
            }
            $table->row([...$cells, $row['total']]);
        }
        $table->total([__('Total'), ...array_values($totals), $data['total']]);

        $table = $document->table(__('By the drawer or account that received it'))
            ->column(__('Account'))->column(__('Kind'))->column(__('Receipts'), Table::NUMBER);
        foreach ($methods as $method) {
            $table->column(Labels::of('PAYMENT_METHOD', $method), Table::MONEY);
        }
        $table->column(__('Total').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['accounts'] as $account) {
            $cells = [$account['name'], Labels::of('MONEY_ACCOUNT_KIND', $account['kind']), $account['receipts']];
            foreach ($methods as $method) {
                $cells[] = $account['methods'][$method] ?? null;
            }
            $table->row([...$cells, $account['total']]);
        }
        $table->total([__('Total'), '', array_sum(array_column($data['accounts'], 'receipts')), ...array_values($totals), $data['total']]);

        $document->note(__('By Sabbath: money received from Sunday to Friday is reported on the coming Sabbath, and a void on the Sabbath it is approved.'));

        return $document;
    }
}
