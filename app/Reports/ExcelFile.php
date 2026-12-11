<?php

namespace App\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A report as an Excel workbook: one sheet for each table, with the report's
 * title, church and period above it. Amounts and counts are numbers, and
 * dates are dates, so the church can add them up or sort them.
 */
final class ExcelFile
{
    public static function write(Document $document, string $path): void
    {
        $bold = new Style(fontBold: true);
        $title = new Style(fontBold: true, fontSize: 14);
        $head = new Style(fontBold: true, backgroundColor: 'E2E8F0', shouldWrapText: true);
        $headRight = $head->withCellAlignment(CellAlignment::RIGHT);
        $section = new Style(fontBold: true, backgroundColor: 'F1F5F9');
        $money = new Style(format: '#,##0.00');
        $number = new Style(format: '#,##0');
        $date = new Style(format: 'dd/mm/yyyy');

        $writer = new Writer;
        $writer->openToFile($path);
        $used = [];

        foreach ($document->tables as $index => $table) {
            $sheet = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName(self::sheetName($table->heading !== '' ? $table->heading : $document->title, $index, $used));

            foreach ($table->columns as $at => $column) {
                $sheet->setColumnWidth(self::width($table, $at), $at + 1);
            }

            $writer->addRow(new Row([Cell::fromValue($document->title, $title)]));
            $writer->addRow(Row::fromValues([$document->church]));
            foreach (array_merge([$document->period], $document->lines) as $line) {
                if ($line !== '') {
                    $writer->addRow(Row::fromValues([$line]));
                }
            }
            if ($table->heading !== '') {
                $writer->addRow(Row::fromValues(['']));
                $writer->addRow(new Row([Cell::fromValue($table->heading, $bold)]));
            }
            $writer->addRow(Row::fromValues(['']));

            $writer->addRow(new Row(array_map(
                fn ($column) => Cell::fromValue($column['label'], $column['type'] === Table::TEXT || $column['type'] === Table::DATE ? $head : $headRight),
                $table->columns,
            )));

            foreach ($table->rows as $row) {
                if ($row['style'] === 'section') {
                    $writer->addRow(new Row([Cell::fromValue((string) ($row['cells'][0] ?? ''), $section)]));

                    continue;
                }

                $cells = [];
                foreach ($table->columns as $at => $column) {
                    $value = $row['cells'][$at] ?? null;
                    $style = match ($column['type']) {
                        Table::MONEY => $money, Table::NUMBER => $number, Table::DATE => $date, default => new Style,
                    };
                    if ($row['style'] === 'total') {
                        $style = $style->withFontBold(true);
                    }

                    $cells[] = match (true) {
                        $value === null || $value === '' => Cell::fromValue('', $style),
                        in_array($column['type'], [Table::MONEY, Table::NUMBER], true) && is_numeric($value) => Cell::fromValue($column['type'] === Table::NUMBER ? (int) $value : (float) $value, $style),
                        $column['type'] === Table::DATE && strtotime((string) $value) !== false => Cell::fromValue(new \DateTimeImmutable((string) $value), $style),
                        default => Cell::fromValue((string) $value, $row['style'] === 'total' ? $bold : null),
                    };
                }
                $writer->addRow(new Row($cells));
            }

            foreach (array_filter(array_merge([$table->note], $index === array_key_last($document->tables) ? $document->notes : [])) as $note) {
                $writer->addRow(Row::fromValues(['']));
                $writer->addRow(Row::fromValues([$note]));
            }
        }

        $writer->close();
    }

    /** Excel allows 31 characters, none of \ / ? * [ ] :, and no name twice. */
    private static function sheetName(string $name, int $index, array &$used): string
    {
        $name = trim(mb_substr(preg_replace('/[\\\\\/?*\[\]:\']/u', ' ', $name), 0, 31)) ?: 'Sheet';
        if (isset($used[mb_strtolower($name)])) {
            $name = trim(mb_substr($name, 0, 28)).' '.($index + 1);
        }
        $used[mb_strtolower($name)] = true;

        return $name;
    }

    private static function width(Table $table, int $at): float
    {
        $type = $table->columns[$at]['type'];
        $longest = min(mb_strlen($table->columns[$at]['label']), 22);

        foreach (array_slice($table->rows, 0, 300) as $row) {
            if ($row['style'] !== 'section') {
                $longest = max($longest, mb_strlen(Table::show($row['cells'][$at] ?? '', $type)));
            }
        }

        return (float) max(8, min(45, $longest + 3));
    }
}
