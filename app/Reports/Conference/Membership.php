<?php

namespace App\Reports\Conference;

use App\Reports\Document;
use App\Reports\Table;
use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/** Membership church by church, and how many people returned tithe (conference_membership_report, part 43). */
class Membership extends ConferenceReport
{
    public function title(): string
    {
        return __('Membership by church');
    }

    public function about(): string
    {
        return __('Members on each church\'s roll today, the baptisms, transfers, deaths and removals recorded in the period, and how many people returned tithe.');
    }

    public function document(ConnectionInterface $db, string $organizationId, string $from, string $to): Document
    {
        $data = self::json($db, 'conference_membership_report(?, ?, ?)', [$organizationId, $from, $to]);
        $document = $this->start($data, $from, $to);
        $keys = ['members', 'joined', 'transfers_in', 'transfers_out', 'deaths', 'removals', 'tithe_givers'];

        $table = $document->table()
            ->column(__('Church'))->column(__('Members today'), Table::NUMBER)
            ->column(__('Baptism or profession of faith'), Table::NUMBER)
            ->column(__('Transfers in'), Table::NUMBER)->column(__('Transfers out'), Table::NUMBER)
            ->column(__('Deaths'), Table::NUMBER)->column(__('Removals'), Table::NUMBER)
            ->column(__('People who returned tithe'), Table::NUMBER);
        $sum = array_fill_keys($keys, 0);
        foreach ($data['churches'] as $church) {
            foreach ($keys as $key) {
                $sum[$key] += (int) $church[$key];
            }
            $table->row([$church['name'], ...array_map(fn ($key) => (int) $church[$key], $keys)]);
        }
        $table->total([__('Total'), ...array_values($sum)]);

        $document->note(__('Members today is the roll on :date; the other columns are what was recorded with a date in the period. Baptism or profession of faith includes members taken back by rebaptism.', ['date' => Labels::date($data['today'])]));
        $document->note(__('People who returned tithe counts the givers named on tithe receipts in the period. It is a number only: no giver is named to the conference.'));

        return $document;
    }
}
