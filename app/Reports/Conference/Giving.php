<?php

namespace App\Reports\Conference;

use App\Reports\Document;
use App\Reports\Table;
use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** Tithe and conference offerings, church by church and month by month (conference_giving_report, part 43). */
class Giving extends ConferenceReport
{
    public function title(): string
    {
        return __('Tithe and offerings by church');
    }

    public function about(): string
    {
        return __('What each church received: tithe and conference offerings for the conference, and the total for the church\'s own funds, with the totals month by month.');
    }

    public function document(ConnectionInterface $db, string $organizationId, string $from, string $to): Document
    {
        $data = self::json($db, 'conference_giving_report(?, ?, ?)', [$organizationId, $from, $to]);
        $document = $this->start($data, $from, $to);
        $funds = $data['funds'];

        $table = $document->table(__('By church'))->column(__('Church'));
        foreach ($funds as $fund) {
            $table->column(Labels::local($fund['name'], $fund['name_local']), Table::MONEY);
        }
        $table->column(__('Total for the conference').' ('.$document->currency.')', Table::MONEY)
            ->column(__('The church\'s own funds'), Table::MONEY)->column(__('All received'), Table::MONEY)
            ->column(__('Months closed up to'), Table::DATE);

        $sum = array_fill_keys(array_column($funds, 'code'), 0.0);
        $all = $local = 0.0;
        foreach ($data['churches'] as $church) {
            $cells = [self::church($church, $document)];
            foreach ($funds as $fund) {
                $amount = $church['collected'][$fund['code']] ?? null;
                $cells[] = $amount;
                if (self::counted($church, $document)) {
                    $sum[$fund['code']] += (float) $amount;
                }
            }
            if (self::counted($church, $document)) {
                $all += (float) $church['total'];
                $local += (float) $church['local'];
            }
            $table->row([...$cells, $church['total'], $church['local'], (float) $church['total'] + (float) $church['local'], $church['closed_through']]);
        }
        $table->total([__('Total'), ...array_values($sum), $all, $local, $all + $local, '']);

        $table = $document->table(__('Month by month, all churches'))->column(__('Month'));
        foreach ($funds as $fund) {
            $table->column(Labels::local($fund['name'], $fund['name_local']), Table::MONEY);
        }
        $table->column(__('Total for the conference').' ('.$document->currency.')', Table::MONEY)
            ->column(__('The churches\' own funds'), Table::MONEY)->column(__('All received'), Table::MONEY);
        foreach ($data['months'] as $month) {
            $cells = [Labels::day($month['month'], 'F Y')];
            foreach ($funds as $fund) {
                $cells[] = $month['collected'][$fund['code']] ?? null;
            }
            $table->row([...$cells, $month['total'], $month['local'], (float) $month['total'] + (float) $month['local']]);
        }
        $table->total([__('Total'), ...array_values($sum), $all, $local, $all + $local]);

        $document->note(__('Receipts less voids, by the actual date. A month a church has not closed yet may still change.'));
        $document->note(__('Totals per church only: no giver is named. A church\'s own funds (local offerings and the like) are one total; which fund, and what the church spent or holds, is not shown.'));
        self::currencyNote($data['churches'], $document);

        return $document;
    }
}
