<?php

namespace App\Messaging;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * A list of names and phones for an SMS to many people, read from a spreadsheet.
 *
 * The sheet has a "Phone" column and, if the wording uses names, a "Name"
 * column (the headings may be in Swahili: Simu, Jina). A sheet with no
 * headings is read too: the column that holds phone numbers is found by its
 * first row. Only the reading is done here; which phones are right, and who
 * gets the message, is decided by the database (bulk_sms_audience).
 */
class PhoneList
{
    public const MAX_ROWS = 5000;

    private const PHONE = ['phone', 'phone number', 'mobile', 'mobile phone', 'mobile number', 'number', 'simu', 'namba ya simu', 'namba', 'nambari ya simu'];

    private const NAME = ['name', 'full name', 'names', 'jina', 'jina kamili', 'majina'];

    /** Write the template: the two headings and nothing else. */
    public static function writeTemplate(string $path): void
    {
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Name', 'Phone']));
        $writer->close();
    }

    /**
     * @return array{rows: list<array{name: string, phone: string}>, problem: ?string}
     */
    public static function read(string $path, string $extension): array
    {
        $reader = strtolower($extension) === 'csv' ? new CsvReader : new XlsxReader;
        $reader->open($path);

        $rows = [];
        $phoneAt = $nameAt = null;
        $started = false;

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(self::text(...), $row->toArray());

                    if (implode('', $cells) === '') {
                        continue;
                    }

                    if (! $started) {
                        $started = true;
                        $headings = array_map(fn ($cell) => strtolower(trim($cell)), $cells);

                        foreach ($headings as $index => $heading) {
                            $phoneAt ??= in_array($heading, self::PHONE, true) ? $index : null;
                            $nameAt ??= in_array($heading, self::NAME, true) ? $index : null;
                        }

                        if ($phoneAt !== null) {
                            continue;      // a row of headings
                        }

                        // no headings: the first cell that reads as a phone number says where the phones are
                        foreach ($cells as $index => $cell) {
                            if (preg_match('/^\+?[\d\s().-]{7,20}$/', $cell) && strlen(preg_replace('/\D/', '', $cell)) >= 7) {
                                $phoneAt = $index;
                                break;
                            }
                        }

                        if ($phoneAt === null) {
                            return ['rows' => [], 'problem' => __('No column of phone numbers was found. Give the sheet a "Phone" heading, or download the template.')];
                        }

                        $nameAt = null;
                        foreach ($cells as $index => $cell) {
                            if ($index !== $phoneAt && $cell !== '') {
                                $nameAt = $index;
                                break;
                            }
                        }
                    }

                    $phone = $cells[$phoneAt] ?? '';
                    $name = $nameAt === null ? '' : ($cells[$nameAt] ?? '');

                    if ($phone === '' && $name === '') {
                        continue;
                    }

                    $rows[] = ['name' => $name, 'phone' => $phone];

                    if (count($rows) > self::MAX_ROWS) {
                        return ['rows' => [], 'problem' => __('The list has more than :count rows. Send it in parts.', ['count' => number_format(self::MAX_ROWS)])];
                    }
                }

                break;      // the first sheet only
            }
        } finally {
            $reader->close();
        }

        if ($rows === []) {
            return ['rows' => [], 'problem' => __('The list has no phone numbers in it.')];
        }

        return ['rows' => $rows, 'problem' => null];
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_float($value) && floor($value) === $value => number_format($value, 0, '', ''),
            is_scalar($value) => trim(preg_replace('/\s+/u', ' ', (string) $value)),
            default => '',
        };
    }
}
