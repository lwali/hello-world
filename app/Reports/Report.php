<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * One of the church's reports. The figures are worked out by a database
 * function (parts 31 and 36), which also checks the permission; a Report only
 * arranges them into tables, the same for the screen, Excel and PDF.
 */
abstract class Report
{
    /** The reports of the Reports screen, by the name used in their address. */
    public const ALL = [
        'collection-summary' => CollectionSummary::class,
        'cash-collection' => CashCollection::class,
        'daily-collection' => DailyCollection::class,
        'treasurer' => TreasurerFull::class,
        'stewardship' => Stewardship::class,
        'departments' => DepartmentTotals::class,
        'detailed-collections' => DetailedCollections::class,
        'balances' => Balances::class,
        'my-collection' => MyCollection::class,
    ];

    /** Every permission named here is needed (the database asks for the same). */
    public const PERMISSIONS = ['ledger.view'];

    /** False for a report of one day (current balances). */
    public const RANGE = true;

    /** True for a report that opens on today instead of the current month (the teller's own day). */
    public const DAILY = false;

    public static function find(string $key): ?self
    {
        $class = self::ALL[$key] ?? null;

        return $class ? new $class : null;
    }

    abstract public function title(): string;

    /** One sentence on what the report shows, for the list of reports. */
    abstract public function about(): string;

    abstract public function document(ConnectionInterface $db, string $from, string $to): Document;

    protected function start(ConnectionInterface $db, string $from, string $to): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'currency_code']);

        return new Document(
            $this->title(),
            (string) $church?->name,
            static::RANGE
                ? __(':from to :to', ['from' => Labels::date($from), 'to' => Labels::date($to)])
                : __('As at :date', ['date' => Labels::date($to)]),
            (string) $church?->currency_code,
        );
    }

    protected static function json(ConnectionInterface $db, string $call, array $arguments): array
    {
        return json_decode((string) $db->scalar("select {$call}", $arguments), true) ?? [];
    }

    /** "Sat 12 Dec" for a Sabbath column; an open Sabbath is marked, as its figures may still change. */
    protected static function sabbath(string $date, ?string $closedThrough): string
    {
        return Labels::day($date, 'j M').($closedThrough === null || $date > $closedThrough ? ' *' : '');
    }

    protected static function openNote(array $sabbaths, ?string $closedThrough): ?string
    {
        foreach ($sabbaths as $sabbath) {
            if ($closedThrough === null || $sabbath > $closedThrough) {
                return __('* A Sabbath that is not closed yet: its figures may still change.');
            }
        }

        return null;
    }
}
