<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * A budget beside what was really earned and spent, up to a day of its year
 * (budget_report, part 36): by the actual date, for any version of a budget.
 */
final class BudgetAgainstActual
{
    public static function figures(ConnectionInterface $db, string $budgetId, ?string $asOf = null): array
    {
        return json_decode((string) $db->scalar('select budget_report(?, ?)', [$budgetId, $asOf]), true);
    }

    public static function document(ConnectionInterface $db, array $data): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'currency_code']);
        $document = new Document(
            __('Budget against actual'),
            (string) $church?->name,
            __(':from to :to', ['from' => Labels::date($data['from']), 'to' => Labels::date($data['as_of'])]),
            (string) $church?->currency_code,
        );
        $document->line(__(':name, :year, version :version (:status)', [
            'name' => $data['name'], 'year' => $data['fiscal_year'], 'version' => $data['version'],
            'status' => Labels::of('BUDGET_STATUS', $data['status']),
        ]));

        foreach (['income' => __('Income'), 'expense' => __('Expenses')] as $type => $heading) {
            $lines = array_values(array_filter($data['lines'], fn ($l) => $l['account_type'] === $type));
            $extra = array_values(array_filter($data['no_line'], fn ($l) => $l['account_type'] === $type));
            if ($lines === [] && $extra === []) {
                continue;
            }

            $table = $document->table($heading)
                ->column(__('Account'))->column(__('Fund'))->column(__('Department'))
                ->column(__('Budget for the year').' ('.$document->currency.')', Table::MONEY)
                ->column(__('Budget to date'), Table::MONEY)
                ->column($type === 'income' ? __('Earned') : __('Spent'), Table::MONEY)
                ->column($type === 'income' ? __('Still to earn') : __('Left to spend'), Table::MONEY)
                ->column('%', Table::TEXT);

            $sum = ['budgeted' => 0.0, 'budget_to_date' => 0.0, 'actual' => 0.0];
            foreach ($lines as $line) {
                foreach ($sum as $key => $value) {
                    $sum[$key] += (float) $line[$key];
                }
                $table->row([
                    $line['account_code'].' '.Labels::local(__($line['account']), $line['account_local']),
                    Labels::local($line['fund'], $line['fund_local']), $line['department'],
                    $line['budgeted'], $line['budget_to_date'], $line['actual'], $line['left'],
                    $line['percent'] !== null ? number_format((float) $line['percent'], 1) : '',
                ]);
            }
            if ($extra !== []) {
                $table->section($type === 'income' ? __('Earned with no budget line') : __('Spent with no budget line'));
                foreach ($extra as $line) {
                    $sum['actual'] += (float) $line['actual'];
                    $table->row([
                        $line['account_code'].' '.Labels::local(__($line['account']), $line['account_local']),
                        Labels::local($line['fund'], $line['fund_local']), '', null, null, $line['actual'], -1 * (float) $line['actual'], '',
                    ]);
                }
            }
            $table->total([
                __('Total'), '', '', $sum['budgeted'], $sum['budget_to_date'], $sum['actual'], $sum['budgeted'] - $sum['actual'],
                $sum['budgeted'] > 0 ? number_format($sum['actual'] * 100 / $sum['budgeted'], 1) : '',
            ]);
        }

        $document->note(__('By the actual date of each entry. "Budget to date" is the share of the year that has passed (:percent%) of the year\'s budget.', [
            'percent' => number_format((float) $data['share_of_year'] * 100, 1),
        ]));

        return $document;
    }
}
