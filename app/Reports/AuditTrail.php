<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Database\ConnectionInterface;

/**
 * The audit log in the words of a reader: who added, changed or deleted which
 * record, when, and what the change was. The lines are audit_trail's (part
 * 39), which asks for 'audit.view' and never gives a password or a secret.
 */
final class AuditTrail
{
    /** The most lines written to a file. */
    public const FILE_LINES = 5000;

    /** Fields that name a record, most telling first. */
    private const NAMES = ['receipt_number', 'voucher_number', 'transfer_number', 'request_number', 'entry_number', 'run_number',
        'name', 'full_name', 'label', 'code', 'description', 'file_name', 'event_type', 'permission_code', 'key'];

    /** @return list<object> */
    public static function lines(ConnectionInterface $db, string $from, string $to, ?string $table, ?string $userId, ?string $action,
        ?string $search, ?int $before = null, int $limit = 100): array
    {
        return $db->select('select * from audit_trail(?, ?, ?, ?, ?, null, ?, ?, ?)', [
            $from, $to, $table ?: null, $userId ?: null, $action ?: null, trim((string) $search) ?: null, $before, $limit,
        ]);
    }

    public static function table(string $name): string
    {
        return Labels::of('AUDIT_TABLE', $name) ?? ucfirst(str_replace('_', ' ', $name));
    }

    /** A value of the log as one short piece of text. */
    public static function value(mixed $value, int $length = 60): string
    {
        $text = match (true) {
            $value === null => '—',
            is_bool($value) => $value ? __('yes') : __('no'),
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1).'…' : $text;
    }

    /** The name a record goes by, from its own fields: a number, a name, an amount. */
    public static function name(object $line): string
    {
        $row = json_decode((string) ($line->new_data ?? $line->old_data ?? '{}'), true) ?: [];

        if (isset($row['first_name'], $row['last_name'])) {
            return trim($row['first_name'].' '.$row['last_name']);
        }
        foreach (self::NAMES as $field) {
            if (isset($row[$field]) && is_scalar($row[$field]) && trim((string) $row[$field]) !== '') {
                return self::value($row[$field], 50);
            }
        }
        foreach (['total_amount', 'amount'] as $field) {
            if (isset($row[$field]) && is_numeric($row[$field])) {
                return Labels::money($row[$field]);
            }
        }

        return '';
    }

    /**
     * What a line did, as short pieces: for a change, each field with its
     * value before and after; for a record added or deleted, its name.
     *
     * @return list<string>
     */
    public static function what(object $line): array
    {
        if ($line->action !== 'UPDATE') {
            return array_filter([self::name($line)]);
        }

        $pieces = [];
        foreach (json_decode((string) $line->changed, true) ?: [] as $field => $change) {
            $pieces[] = __(':field: :old → :new', ['field' => $field, 'old' => self::value($change['old'] ?? null), 'new' => self::value($change['new'] ?? null)]);
        }

        return $pieces;
    }

    public static function document(ConnectionInterface $db, string $from, string $to, ?string $table, ?string $userId, ?string $action, ?string $search): Document
    {
        $church = $db->table('churches')->where('id', $db->scalar('select current_church_id()'))->first(['name', 'timezone']);
        $lines = self::lines($db, $from, $to, $table, $userId, $action, $search, null, self::FILE_LINES);

        $document = new Document(
            __('Audit log'),
            (string) $church?->name,
            __(':from to :to', ['from' => Labels::date($from), 'to' => Labels::date($to)]),
        );
        $sheet = $document->table()
            ->column(__('When'))->column(__('Who'))->column(__('Record'))->column(__('Name or number'))
            ->column(__('What was done'))->column(__('What changed'))->column(__('From address'));
        foreach ($lines as $line) {
            $sheet->row([
                Labels::time($line->occurred_at, (string) $church?->timezone, 'j M Y H:i:s'),
                $line->user_name ?? __('The system'),
                self::table($line->table_name),
                self::name($line),
                Labels::of('AUDIT_ACTION', $line->action),
                $line->action === 'UPDATE' ? implode('; ', self::what($line)) : '',
                $line->client_ip,
            ]);
        }
        if (count($lines) === self::FILE_LINES) {
            $document->note(__('Only the newest :count lines of the period are in this file. Choose a shorter period for the rest.', ['count' => number_format(self::FILE_LINES)]));
        }

        return $document;
    }
}
