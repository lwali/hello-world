<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** Report 1: what was collected for each kind of giving, Sabbath by Sabbath (collection_summary, part 36). */
class CollectionSummary extends Report
{
    public function title(): string
    {
        return __('Collection summary');
    }

    public function about(): string
    {
        return __('What was collected for each kind of giving, Sabbath by Sabbath.');
    }

    public function document(ConnectionInterface $db, string $from, string $to): Document
    {
        $data = self::json($db, 'collection_summary(?, ?)', [$from, $to]);
        $document = $this->start($db, $from, $to);
        $sabbaths = $data['sabbaths'];

        $table = $document->table('', self::openNote($sabbaths, $data['closed_through']))
            ->column(__('Giving'));
        foreach ($sabbaths as $sabbath) {
            $table->column(self::sabbath($sabbath, $data['closed_through']), Table::MONEY);
        }
        $table->column(__('Total').' ('.$document->currency.')', Table::MONEY)->column(__('Receipts'), Table::NUMBER);

        $totals = array_fill_keys($sabbaths, 0.0);
        $all = 0.0;
        foreach ($data['categories'] as $category) {
            $cells = [Labels::local($category['name'], $category['name_local'])];
            foreach ($sabbaths as $sabbath) {
                $amount = $category['by_sabbath'][$sabbath] ?? null;
                $cells[] = $amount;
                $totals[$sabbath] += (float) $amount;
            }
            $all += (float) $category['total'];
            $table->row([...$cells, $category['total'], $category['receipts']]);
        }
        $table->total([__('Total'), ...array_values($totals), $all, $data['receipts']]);

        $document->note(__('By Sabbath: money received from Sunday to Friday is reported on the coming Sabbath, and a void on the Sabbath it is approved.'));
        if ($data['voids'] > 0) {
            $document->note(trans_choice(':count void is taken off in this period.|:count voids are taken off in this period.', $data['voids'], ['count' => $data['voids']]));
        }

        return $document;
    }
}
