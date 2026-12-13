<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * The fixed asset register as it stood on one day: what the church holds,
 * category by category, with cost and book value, and what has left it
 * (asset_register, asset_register_totals, part 44). The database checks who
 * asks.
 */
final class AssetRegister
{
    public static function document(ConnectionInterface $db, string $day): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'currency_code']);
        $rows = collect($db->select('select * from asset_register(?)', [$day]));
        $totals = json_decode((string) $db->scalar('select asset_register_totals(?)', [$day]), true);

        $document = new Document(
            __('Fixed asset register'),
            (string) $church?->name,
            __('As at :day', ['day' => Labels::date($day)]),
            (string) $church?->currency_code,
        );
        $document->line(__(':lines assets, :items items in all', ['lines' => number_format($totals['lines']), 'items' => number_format($totals['items'])]));

        $held = $rows->whereIn('status', ['in_use', 'in_repair']);
        $table = $document->table(__('Assets the church holds'))
            ->column(__('Tag'))->column(__('Asset'))->column(__('Quantity'), Table::NUMBER)
            ->column(__('Place'))->column(__('Department'))->column(__('Person who looks after it'))
            ->column(__('Acquired'), Table::DATE)->column(__('Cost').' ('.$document->currency.')', Table::MONEY)
            ->column(__('Written down'), Table::MONEY)->column(__('Book value'), Table::MONEY)
            ->column(__('Condition'))->column(__('Last checked'), Table::DATE);

        foreach ($held->groupBy(fn ($a) => (string) $a->category_name) as $category => $assets) {
            $table->section($category === '' ? __('No category') : __($category));
            foreach ($assets as $a) {
                $table->row([
                    $a->tag_number,
                    trim($a->name.' '.trim($a->model.' '.$a->serial_number)),
                    $a->quantity, $a->location, $a->group_name, $a->custodian_name, $a->acquired_date,
                    $a->cost, $a->depreciation, $a->book_value,
                    Labels::of('ASSET_CONDITION', $a->condition).($a->status === 'in_repair' ? ', '.mb_strtolower(Labels::of('ASSET_STATUS', 'in_repair')) : ''),
                    $a->last_checked_on,
                ]);
            }
            $table->total([
                __('Total'), '', $assets->sum('quantity'), '', '', '', '',
                $assets->sum('cost'), $assets->sum('depreciation'), $assets->sum('book_value'), '', '',
            ]);
        }
        $table->total([
            __('Total of the register'), '', $totals['items'], '', '', '', '',
            $totals['cost'], $totals['depreciation'], $totals['book_value'], '', '',
        ]);

        $gone = $rows->whereIn('status', ['lost', 'disposed']);
        if ($gone->isNotEmpty()) {
            $table = $document->table(__('Lost or disposed of'))
                ->column(__('Tag'))->column(__('Asset'))->column(__('Quantity'), Table::NUMBER)
                ->column(__('Acquired'), Table::DATE)->column(__('Cost').' ('.$document->currency.')', Table::MONEY)
                ->column(__('Left on'), Table::DATE)->column(__('How'))->column(__('Sold for'), Table::MONEY)->column(__('Note'));
            foreach ($gone->sortByDesc('disposed_date') as $a) {
                $table->row([
                    $a->tag_number, $a->name, $a->quantity, $a->acquired_date, $a->cost, $a->disposed_date,
                    $a->status === 'lost' ? Labels::of('ASSET_STATUS', 'lost') : Labels::of('ASSET_DISPOSAL', $a->disposal_method),
                    $a->disposal_value, $a->status_note,
                ]);
            }
            $table->total([__('Total'), '', $gone->sum('quantity'), '', $gone->sum('cost'), '', '', $gone->sum('disposal_value'), '']);
        }

        $document->note(__('The register is a list kept beside the books: what is bought is an expense of the fund that paid, on the day it is paid. Book value is the cost written down in equal monthly parts over the useful life; an asset with no useful life, such as land, keeps its cost. Place, keeper and condition are as recorded today.'));

        return $document;
    }
}
