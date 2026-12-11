<?php

namespace App\Reports;

use App\Support\Labels;

/**
 * One table of a report: its columns and its rows, as plain values. The
 * screen, the Excel file and the PDF each lay the same table out.
 *
 * A column is text, money, a whole number or a date (Y-m-d). A row may be a
 * section heading (one text across the table) or a total (shown in bold).
 */
final class Table
{
    public const TEXT = 'text';

    public const MONEY = 'money';

    public const NUMBER = 'number';

    public const DATE = 'date';

    /** @var list<array{label: string, type: string}> */
    public array $columns = [];

    /** @var list<array{cells: list<mixed>, style: ?string}> */
    public array $rows = [];

    public function __construct(public string $heading = '', public ?string $note = null) {}

    public function column(string $label, string $type = self::TEXT): static
    {
        $this->columns[] = ['label' => $label, 'type' => $type];

        return $this;
    }

    public function row(array $cells, ?string $style = null): static
    {
        $this->rows[] = ['cells' => array_values($cells), 'style' => $style];

        return $this;
    }

    public function section(string $title): static
    {
        return $this->row([$title], 'section');
    }

    public function total(array $cells): static
    {
        return $this->row($cells, 'total');
    }

    /** A cell as the screen and the PDF write it. */
    public static function show(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            self::MONEY => is_numeric($value) ? number_format((float) $value, 2) : (string) $value,
            self::NUMBER => is_numeric($value) ? number_format((float) $value) : (string) $value,
            self::DATE => Labels::day((string) $value),
            default => (string) $value,
        };
    }
}
