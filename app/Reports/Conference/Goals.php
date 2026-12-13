<?php

namespace App\Reports\Conference;

use App\Reports\Document;
use App\Reports\Table;
use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** The conference's goals against what each church collected this fiscal year (conference_goals_by_church, part 43). */
class Goals extends ConferenceReport
{
    public const RANGE = false;

    public function title(): string
    {
        return __('Goals by church');
    }

    public function about(): string
    {
        return __('The goals the conference gave each church for tithe and offerings, and what each church has collected against them this year.');
    }

    public function document(ConnectionInterface $db, string $organizationId, string $from, string $to): Document
    {
        $data = self::json($db, 'conference_goals_by_church(?, ?)', [$organizationId, $to]);
        $document = $this->start($data, $from, $data['as_of']);
        $shown = 0;

        foreach ($data['funds'] as $fund) {
            $lines = [];
            foreach ($data['churches'] as $church) {
                $figures = $church['funds'][$fund['code']] ?? null;
                if ($figures !== null && ($figures['goal'] !== null || (float) $figures['collected'] != 0.0)) {
                    $lines[] = [$church, $figures];
                }
            }
            if ($lines === []) {
                continue;
            }
            $shown++;

            $table = $document->table(Labels::local($fund['name'], $fund['name_local']))
                ->column(__('Church'))->column(__('Fiscal year'))
                ->column(__('Goal for the year').' ('.$document->currency.')', Table::MONEY)
                ->column(__('Goal to date'), Table::MONEY)->column(__('Collected'), Table::MONEY)
                ->column(__('Still to collect'), Table::MONEY)->column('%');
            $sum = ['goal' => 0.0, 'goal_to_date' => 0.0, 'collected' => 0.0, 'against' => 0.0];
            foreach ($lines as [$church, $figures]) {
                $goal = $figures['goal'];
                if (self::counted($church, $document)) {
                    $sum['goal'] += (float) $goal;
                    $sum['goal_to_date'] += (float) $figures['goal_to_date'];
                    $sum['collected'] += (float) $figures['collected'];
                    $sum['against'] += $goal === null ? 0.0 : (float) $figures['collected'];
                }
                $table->row([
                    self::church($church, $document), $church['fiscal_year'], $goal, $figures['goal_to_date'], $figures['collected'],
                    $goal === null ? null : max(0, (float) $goal - (float) $figures['collected']),
                    (float) $goal > 0 ? number_format((float) $figures['collected'] * 100 / (float) $goal, 1) : '',
                ]);
            }
            $table->total([
                __('Total'), '', $sum['goal'], $sum['goal_to_date'], $sum['collected'], max(0, $sum['goal'] - $sum['against']),
                $sum['goal'] > 0 ? number_format($sum['against'] * 100 / $sum['goal'], 1) : '',
            ]);
        }

        if ($shown === 0) {
            $document->table()->column(__('Church'))->column(__('Goal for the year'), Table::MONEY)->column(__('Collected'), Table::MONEY);
        }

        $document->note(__('Each church types the goals the conference gave it on its own Conference goals page. A church with no goal for a fund shows what it collected and no goal.'));
        $document->note(__('Collected is receipts less voids from the start of the church\'s fiscal year to the day of the report. "Goal to date" is the goal of the months up to and including that day\'s month; the percentage and the total still to collect count only churches that have a goal.'));
        self::currencyNote($data['churches'], $document);

        return $document;
    }
}
