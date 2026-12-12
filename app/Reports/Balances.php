<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** Report 9: what each fund holds and where the money is, on one day (current_balances, part 31). */
class Balances extends Report
{
    public const RANGE = false;

    public function title(): string
    {
        return __('Current balances');
    }

    public function about(): string
    {
        return __('What each fund holds and what is in each drawer, safe and account, today or on an earlier day.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $data = self::json($db, 'current_balances(?)', [$to]);
        $document = $this->start($db, $from, $data['date']);

        $table = $document->table(__('What each fund holds'))
            ->column(__('Fund'))->column(__('Department'))->column(__('Balance').' ('.$document->currency.')', Table::MONEY);
        foreach ([['conference', __('A. Held for the conference')], ['church', __('B. The church\'s own funds')]] as [$class, $title]) {
            $funds = array_filter($data['funds'], fn ($f) => ($f['fund_class'] === 'conference') === ($class === 'conference'));
            $table->section($title);
            foreach ($funds as $fund) {
                $table->row([Labels::local($fund['name'], $fund['name_local']), $fund['department'], $fund['balance']]);
            }
            $table->total([__('Total :letter', ['letter' => $class === 'conference' ? 'A' : 'B']), '', array_sum(array_column($funds, 'balance'))]);
        }
        $table->total([__('Total A + B'), '', array_sum(array_column($data['funds'], 'balance'))]);

        $table = $document->table(__('Where the money is'))
            ->column(__('Account'))->column(__('Kind'))->column(__('Balance').' ('.$document->currency.')', Table::MONEY);
        foreach ($data['accounts'] as $account) {
            $table->row([$account['name'], Labels::of('MONEY_ACCOUNT_KIND', $account['kind']), $account['balance']]);
        }
        if ((float) $data['other_assets'] != 0.0) {
            $table->row([__('Held outside the money accounts'), '', $data['other_assets']]);
        }
        $table->total([__('Total'), '', array_sum(array_column($data['accounts'], 'balance')) + (float) $data['other_assets']]);

        $document->note(__('By the actual date. The two totals are the same money, seen two ways.'));

        return $document;
    }
}
