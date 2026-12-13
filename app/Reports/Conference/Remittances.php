<?php

namespace App\Reports\Conference;

use App\Reports\Document;
use App\Reports\Table;
use Illuminate\Database\ConnectionInterface;

/** What each church holds for the conference and what it has sent on (conference_remittance_report, part 43). */
class Remittances extends ConferenceReport
{
    public function title(): string
    {
        return __('Remittances by church');
    }

    public function about(): string
    {
        return __('What each church owed the conference at the start, what it collected and remitted in the period, and what it still owes.');
    }

    public function document(ConnectionInterface $db, string $organizationId, string $from, string $to): Document
    {
        $data = self::json($db, 'conference_remittance_report(?, ?, ?)', [$organizationId, $from, $to]);
        $document = $this->start($data, $from, $to);
        $other = collect($data['churches'])->contains(fn ($church) => (float) $church['other'] != 0.0);

        $table = $document->table()
            ->column(__('Church'))->column(__('Owed at the start').' ('.$document->currency.')', Table::MONEY)
            ->column(__('Collected'), Table::MONEY)->column(__('Remitted'), Table::MONEY);
        if ($other) {
            $table->column(__('Other entries'), Table::MONEY);
        }
        $table->column(__('Owed at the end'), Table::MONEY)->column(__('Last remittance'), Table::DATE)
            ->column(__('On vouchers not yet paid'), Table::MONEY);

        $keys = ['owed_start', 'collected', 'remitted', ...($other ? ['other'] : []), 'owed_end'];
        $sum = array_fill_keys([...$keys, 'waiting'], 0.0);
        foreach ($data['churches'] as $church) {
            if (self::counted($church, $document)) {
                foreach ($sum as $key => $value) {
                    $sum[$key] += (float) $church[$key];
                }
            }
            $table->row([
                self::church($church, $document), ...array_map(fn ($key) => $church[$key], $keys),
                $church['last_remitted_on'], (float) $church['waiting'] > 0 ? $church['waiting'] : null,
            ]);
        }
        $table->total([__('Total'), ...array_map(fn ($key) => $sum[$key], $keys), '', $sum['waiting'] > 0 ? $sum['waiting'] : null]);

        $document->note(__('Owed is the tithe and conference offerings a church has received and not yet sent on. Remitted is the remittance vouchers it paid in the period, less any that were voided.'));
        if ($other) {
            $document->note(__('Other entries are opening balances and corrections a church posted to the money it holds for the conference.'));
        }
        $document->note(__('A voucher not yet paid is a remittance a church has prepared that still waits for approval or payment today.'));
        self::currencyNote($data['churches'], $document);

        return $document;
    }
}
