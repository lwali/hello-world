<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * Report 5, the stewardship report (Ripoti ya uwakili): how many people
 * returned tithe each month, who started and who stopped, and each giver's
 * tithe month by month (stewardship_report, part 36).
 */
class Stewardship extends Report
{
    public const PERMISSIONS = ['ledger.view', 'receipts.view'];

    public function title(): string
    {
        return __('Stewardship report');
    }

    public function about(): string
    {
        return __('How many people returned tithe each month, who started and who stopped, and each giver\'s tithe month by month.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $data = self::json($db, 'stewardship_report(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);
        $months = array_column($data['months'], 'month');

        $document->line(__(':with of :members members on the roll returned tithe in this period.', ['with' => $data['members_with_tithe'], 'members' => $data['members']]));

        $table = $document->table(__('By month'))
            ->column(__('Month'))->column(__('Returned tithe'), Table::NUMBER)->column(__('For the first time'), Table::NUMBER)
            ->column(__('Did the month before, not this month'), Table::NUMBER)
            ->column(__('Tithe').' ('.$document->currency.')', Table::MONEY)->column(__('Other giving'), Table::MONEY)->column(__('People who gave'), Table::NUMBER);
        foreach ($data['months'] as $month) {
            $table->row([
                Labels::day($month['month'], 'F Y'), $month['tithe_payers'], $month['new_tithe_payers'] ?: null,
                $month['lapsed_tithe_payers'] ?: null, $month['tithe'], $month['other'], $month['givers'],
            ]);
        }
        $table->total([
            __('Total'), $data['tithe_payers'], '', '', array_sum(array_column($data['months'], 'tithe')),
            array_sum(array_column($data['months'], 'other')), $data['givers'],
        ]);

        $table = $document->table(__('By giver'))->column(__('Member number'))->column(__('Name'));
        foreach ($months as $month) {
            $table->column(Labels::day($month, 'M Y'), Table::MONEY);
        }
        $table->column(__('Tithe'), Table::MONEY)->column(__('Other giving'), Table::MONEY);
        foreach ($data['people'] as $person) {
            $table->row([
                $person['member_number'], $person['name'],
                ...array_map(fn ($m) => $person['tithe_by_month'][$m] ?? null, $months),
                $person['tithe'], $person['other'],
            ]);
        }

        $document->note(__('A month is the Sabbaths that fall in it. Only giving in a person\'s own name is counted; voided receipts are left out.'));

        return $document;
    }
}
