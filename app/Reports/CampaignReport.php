<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * How far the church's campaigns have come (a building project, Ingathering,
 * a special project): every campaign on one line, or one campaign with its
 * months, its pledges and the giving without a pledge. The figures are the
 * database's (campaigns_overview, campaign_report, part 45), which checks who
 * asks and leaves the names out for a user who may not see givers.
 */
final class CampaignReport
{
    public static function overview(ConnectionInterface $db, ?string $day): Document
    {
        $data = self::json($db, 'campaigns_overview(?)', [$day]);
        $document = self::start($db, __('Campaigns'), $data['as_of']);

        $table = $document->table()
            ->column(__('Campaign'))->column(__('Receipted under'))->column(__('Starts'), Table::DATE)->column(__('Ends'), Table::DATE)
            ->column(__('Goal').' ('.$document->currency.')', Table::MONEY)->column(__('Pledges'), Table::NUMBER)
            ->column(__('Pledged'), Table::MONEY)->column(__('Received'), Table::MONEY)
            ->column(__('Still expected on pledges'), Table::MONEY)->column(__('Of the goal'));
        foreach ($data['campaigns'] as $c) {
            $table->row([
                $c['name'], Labels::local($c['category'], $c['category_local']), $c['start_date'], $c['end_date'],
                $c['goal'], $c['pledges'], $c['pledged'], $c['received'], $c['outstanding'], self::percent($c['percent']),
            ]);
        }
        $table->total([
            __('Total'), '', '', '', array_sum(array_column($data['campaigns'], 'goal')), array_sum(array_column($data['campaigns'], 'pledges')),
            array_sum(array_column($data['campaigns'], 'pledged')), array_sum(array_column($data['campaigns'], 'received')),
            array_sum(array_column($data['campaigns'], 'outstanding')), '',
        ]);
        $document->note(self::rule());

        return $document;
    }

    public static function document(ConnectionInterface $db, string $campaignId, ?string $day): Document
    {
        return self::build($db, self::json($db, 'campaign_report(?, ?)', [$campaignId, $day]));
    }

    /** The same report from figures already read (the screen reads them once for its cards and its tables). */
    public static function build(ConnectionInterface $db, array $data): Document
    {
        $c = $data['campaign'];
        $t = $data['totals'];
        $document = self::start($db, __('Campaign report'), $data['as_of']);
        $document->line($c['name'].' · '.Labels::local($c['category'], $c['category_local']).' · '.($c['end_date']
            ? __(':from to :to', ['from' => Labels::date($c['start_date']), 'to' => Labels::date($c['end_date'])])
            : __('from :date', ['date' => Labels::date($c['start_date'])])));

        $table = $document->table(__('Where the campaign stands'))->column('')->column($document->currency, Table::MONEY)->column('');
        if ($t['goal'] !== null) {
            $table->row([__('Goal'), $t['goal'], '']);
        }
        $table->row([__('Pledged'), $t['pledged'], trans_choice(':count pledge|:count pledges', (int) $t['pledges'], ['count' => number_format($t['pledges'])])]);
        $table->row([__('Received on pledges'), $t['on_pledges'], '']);
        $table->row([__('Received without a pledge'), $t['other'], (int) $t['other_receipts'] === 0 ? '' : trans_choice(':count receipt|:count receipts', (int) $t['other_receipts'], ['count' => number_format($t['other_receipts'])])]);
        $table->total([__('Received in all'), $t['received'], $t['goal'] > 0 ? __(':percent of the goal', ['percent' => self::percent(round($t['received'] * 100 / $t['goal'], 1))]) : '']);
        $table->row([__('Still expected on pledges'), $t['outstanding'], '']);
        if ($t['goal'] !== null) {
            $short = (float) $t['goal'] - (float) $t['received'];
            $table->row([$short >= 0 ? __('Still to reach the goal') : __('Above the goal'), abs($short), '']);
            $gap = $short - (float) $t['outstanding'];
            if ($short > 0) {
                $table->row([$gap > 0 ? __('Not yet covered by any pledge') : __('Pledges cover the goal, with this much over'), abs($gap), '']);
            }
        }

        $table = $document->table(__('The pledges'))->column('')->column(__('Pledges'), Table::NUMBER)->column($document->currency, Table::MONEY);
        $table->row([__('Paid in full'), $t['paid_in_full'], null]);
        $table->row([__('Part paid'), $t['part_paid'], null]);
        $table->row([__('Nothing given yet'), $t['nothing_yet'], null]);
        $table->row([__('Past the date to be completed by'), $t['overdue'], $t['overdue_amount']]);
        if ((int) $t['withdrawn'] > 0) {
            $table->row([__('Withdrawn (what was given stays counted)'), $t['withdrawn'], $t['withdrawn_given']]);
        }

        $table = $document->table(__('Month by month'))
            ->column(__('Month'))->column(__('Pledged'), Table::MONEY)->column(__('Received on pledges'), Table::MONEY)
            ->column(__('Received without a pledge'), Table::MONEY)->column(__('Received'), Table::MONEY)->column(__('Received so far'), Table::MONEY);
        foreach ($data['months'] as $m) {
            $table->row([Labels::day($m['month'], 'F Y'), $m['pledged'] ?: null, $m['on_pledges'] ?: null, $m['other'] ?: null, $m['received'], $m['running']]);
        }
        $table->total([__('Total'), $t['pledged'], $t['on_pledges'], $t['other'], $t['received'], '']);

        if ($data['names']) {
            $table = $document->table(__('Pledge by pledge'))
                ->column(__('Member number'))->column(__('Name'))->column(__('Pledged on'), Table::DATE)->column(__('To be completed by'), Table::DATE)
                ->column(__('Pledged'), Table::MONEY)->column(__('Given'), Table::MONEY)->column(__('Still to give'), Table::MONEY)
                ->column(__('Last gift'), Table::DATE)->column(__('State'));
            $live = array_values(array_filter($data['pledges'], fn ($p) => ! $p['withdrawn']));
            foreach ($data['pledges'] as $p) {
                $table->row([
                    $p['member_number'], $p['name'], $p['pledge_date'], $p['due_date'], $p['pledged'], $p['paid'], $p['withdrawn'] ? null : $p['outstanding'],
                    $p['last_gift'], self::state($p),
                ]);
            }
            $table->total([__('Total'), '', '', '', array_sum(array_column($live, 'pledged')), array_sum(array_column($data['pledges'], 'paid')), array_sum(array_column($live, 'outstanding')), '', '']);

            if ($data['other'] !== []) {
                $table = $document->table(__('Given without a pledge'))
                    ->column(__('Member number'))->column(__('Name'))->column(__('Receipts'), Table::NUMBER)
                    ->column(__('Given'), Table::MONEY)->column(__('Last gift'), Table::DATE);
                foreach ($data['other'] as $g) {
                    $table->row([$g['member_number'], $g['named'] ? $g['name'] : __('Givers not named'), $g['receipts'], $g['amount'], $g['last_gift']]);
                }
                $table->total([__('Total'), '', array_sum(array_column($data['other'], 'receipts')), $t['other'], '']);
            }
        } else {
            $document->note(__('The names of pledgers and givers are left out: they are shown to those who may see receipts or keep pledges.'));
        }
        $document->note(self::rule());

        return $document;
    }

    /** A pledge's state in the report's words. */
    public static function state(array $pledge): string
    {
        return match (true) {
            $pledge['withdrawn'] => Labels::of('PLEDGE_STATUS', 'cancelled'),
            (float) $pledge['paid'] >= (float) $pledge['pledged'] => __('Paid in full'),
            $pledge['overdue'] => __('Past its date'),
            (float) $pledge['paid'] > 0 => __('Part paid'),
            default => __('Nothing given yet'),
        };
    }

    public static function percent(mixed $percent): string
    {
        return $percent === null ? '' : rtrim(rtrim(number_format((float) $percent, 1), '0'), '.').'%';
    }

    public static function json(ConnectionInterface $db, string $call, array $arguments): array
    {
        return json_decode((string) $db->scalar("select {$call}", $arguments), true) ?? [];
    }

    private static function rule(): string
    {
        return __('Received for a campaign is every receipt line that names one of its pledges, and the giving it is receipted under with no pledge named, received between the campaign\'s start and end. Dates are the day a gift was received; voided receipts are left out.');
    }

    private static function start(ConnectionInterface $db, string $title, string $day): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'currency_code']);

        return new Document($title, (string) $church?->name, __('As at :day', ['day' => Labels::date($day)]), (string) $church?->currency_code);
    }
}
