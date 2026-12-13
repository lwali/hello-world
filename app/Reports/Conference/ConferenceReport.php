<?php

namespace App\Reports\Conference;

use App\Reports\Document;
use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * One of the conference's reports across its churches. The figures are worked
 * out by a database function of part 43, which first checks that the user is a
 * user of the conference and gives totals per church only; a report arranges
 * them into tables, the same for the screen, Excel and PDF.
 */
abstract class ConferenceReport
{
    /** The reports of the Conference reports screen, by the name used in their address. */
    public const ALL = [
        'giving' => Giving::class,
        'remittances' => Remittances::class,
        'goals' => Goals::class,
        'membership' => Membership::class,
    ];

    /** False for a report up to one day (the goals). */
    public const RANGE = true;

    public static function find(string $key): ?self
    {
        $class = self::ALL[$key] ?? null;

        return $class ? new $class : null;
    }

    abstract public function title(): string;

    /** One sentence on what the report shows, for the list of reports. */
    abstract public function about(): string;

    abstract public function document(ConnectionInterface $db, string $organizationId, string $from, string $to): Document;

    protected function start(array $data, string $from, string $to): Document
    {
        return new Document(
            $this->title(),
            (string) $data['organization'],
            static::RANGE
                ? __(':from to :to', ['from' => Labels::date($from), 'to' => Labels::date($to)])
                : __('As at :date', ['date' => Labels::date($to)]),
            (string) ($data['currency'] ?? ''),
        );
    }

    protected static function json(ConnectionInterface $db, string $call, array $arguments): array
    {
        return json_decode((string) $db->scalar("select {$call}", $arguments), true) ?? [];
    }

    /** A church that keeps its books in another currency is named with it and left out of the totals. */
    protected static function counted(array $church, Document $document): bool
    {
        return ($church['currency'] ?? $document->currency) === $document->currency;
    }

    protected static function church(array $church, Document $document): string
    {
        return $church['name'].(self::counted($church, $document) ? '' : ' ('.$church['currency'].')');
    }

    protected static function currencyNote(array $churches, Document $document): void
    {
        foreach ($churches as $church) {
            if (! self::counted($church, $document)) {
                $document->note(__('A church named with another currency keeps its books in it; its figures are not in the totals.'));

                return;
            }
        }
    }
}
