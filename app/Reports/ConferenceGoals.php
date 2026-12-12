<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * The goals the conference gives the church for tithe and offerings, beside
 * what was collected, for a fiscal year up to a day and month by month
 * (conference_goals_report, part 37). By the actual date, like the budget.
 */
final class ConferenceGoals
{
    public static function figures(ConnectionInterface $db, string $fiscalYearId, ?string $asOf = null): array
    {
        return json_decode((string) $db->scalar('select conference_goals_report(?, ?)', [$fiscalYearId, $asOf]), true);
    }

    public static function document(ConnectionInterface $db, array $data): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'currency_code']);
        $document = new Document(
            __('Conference goals'),
            (string) $church?->name,
            __(':from to :to', ['from' => Labels::date($data['from']), 'to' => Labels::date($data['as_of'])]),
            (string) $church?->currency_code,
        );
        $document->line(__('Fiscal year :year', ['year' => $data['fiscal_year']]));
        $funds = $data['funds'];

        $table = $document->table(__('Goals and what was collected'))
            ->column(__('Fund'))->column(__('Goal for the year').' ('.$document->currency.')', Table::MONEY)
            ->column(__('Goal to date'), Table::MONEY)->column(__('Collected'), Table::MONEY)
            ->column(__('Still to collect'), Table::MONEY)->column('%');
        $sum = ['goal' => 0.0, 'goal_to_date' => 0.0, 'collected' => 0.0];
        foreach ($funds as $fund) {
            foreach ($sum as $key => $value) {
                $sum[$key] += (float) $fund[$key];
            }
            $table->row([
                Labels::local($fund['name'], $fund['name_local']), $fund['goal'], $fund['goal_to_date'], $fund['collected'],
                $fund['goal'] === null ? null : max(0, (float) $fund['left']),
                $fund['percent'] !== null ? number_format((float) $fund['percent'], 1) : '',
            ]);
        }
        $table->total([
            __('Total'), $sum['goal'], $sum['goal_to_date'], $sum['collected'], max(0, $sum['goal'] - $sum['collected']),
            $sum['goal'] > 0 ? number_format($sum['collected'] * 100 / $sum['goal'], 1) : '',
        ]);

        $table = $document->table(__('Month by month'))->column(__('Month'));
        foreach ($funds as $fund) {
            $name = Labels::local($fund['name'], $fund['name_local']);
            $table->column(__(':fund: goal', ['fund' => $name]), Table::MONEY)->column(__(':fund: collected', ['fund' => $name]), Table::MONEY);
        }
        foreach ($funds[0]['months'] ?? [] as $at => $month) {
            $cells = [Labels::day($month['start'], 'F Y')];
            foreach ($funds as $fund) {
                $cells[] = $fund['months'][$at]['goal'];
                $cells[] = $fund['months'][$at]['collected'];
            }
            $table->row($cells);
        }
        $cells = [__('Total')];
        foreach ($funds as $fund) {
            $cells[] = $fund['goal'];
            $cells[] = $fund['collected'];
        }
        $table->total($cells);

        $document->note(__('Tithe and conference offerings are received for the conference and sent on to it, so they are not in the church\'s budget. Collected is receipts less voids, by the actual date. "Goal to date" is the goal of the months up to and including :month; a goal that was not given month by month is split into equal monthly portions.', [
            'month' => Labels::day($data['as_of'], 'F Y'),
        ]));

        return $document;
    }
}
