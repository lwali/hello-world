<?php

namespace Tests\Support;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Invented statements in the layouts a bank and M-Pesa give out, written to a
 * temporary file for a test. Every name, number and amount in them is made
 * up: no real statement is kept in the repository.
 */
trait StatementFiles
{
    /** @var list<string> */
    private array $statementFiles = [];

    protected function tearDownStatementFiles(): void
    {
        foreach ($this->statementFiles as $path) {
            @unlink($path);
        }
        $this->statementFiles = [];
    }

    private function statementPath(string $extension): string
    {
        return $this->statementFiles[] = tempnam(sys_get_temp_dir(), 'stmt').'.'.$extension;
    }

    /**
     * A bank statement in NBC's Excel layout: a few rows naming the account,
     * the headings, an OPENING BALANCE row, the lines, and totals underneath.
     * A "Month" column stands among the bank's own, as in a copy a church
     * worked on.
     *
     * @param  list<array{0: string, 1: string, 2: ?string, 3: float}>  $lines  date, description, reference, amount (+ in, - out)
     * @param  list<int>  $leaveOut  lines (counted from 0) to drop after the balances are worked out: a tampered file
     */
    protected function nbcFile(array $lines, float $opening = 0, string $accountNumber = '0111000222333', array $leaveOut = []): string
    {
        $dates = array_column($lines, 0);
        $rows = [
            ['Statement Of Account', '', '', '', '', '', '', '', ''],
            ['Account Number:', '', $accountNumber, '', '', '', '', '', ''],
            ['Product Name:', '', 'CURRENT ACCOUNT', '', '', '', '', '', ''],
            ['Currency Name:', '', 'TZS', '', '', '', '', '', ''],
            ['Branch Name:', '', 'UHURU STREET', '', '', '', '', '', ''],
            ['Cust Name:', '', '', '', '', '', '', '', ''],
            ['Period:', '', date('d-m-Y', strtotime(min($dates))).' to '.date('d-m-Y', strtotime(max($dates))), '', '', '', '', '', ''],
            ['Date', 'Month', 'Branch', 'Description', 'Reference', 'Value Date', 'Debit', 'Credit', 'Balance'],
            [min($dates), date('M', strtotime(min($dates))), 5, 'OPENING BALANCE', '', min($dates), 0, 0, $opening],
        ];

        $balance = $opening;
        foreach ($lines as $index => [$date, $description, $reference, $amount]) {
            $balance = round($balance + $amount, 2);
            if (! in_array($index, $leaveOut, true)) {
                $rows[] = [$date, date('M', strtotime($date)), 9, $description, $reference ?? '', $date, $amount < 0 ? -$amount : 0, $amount > 0 ? $amount : 0, $balance];
            }
        }

        $rows[] = ['Opening Balance:', '', '=I9', '', '', '', '', '', ''];
        $rows[] = ['Total Debit Amt:', '', '=SUM(G10:G99)', '', '', '', '', '', ''];
        $rows[] = ['Closing Balance:', '', '=I99', '', '', '', '', '', ''];

        return $this->xlsx($rows);
    }

    /**
     * The rows of an M-Pesa till statement as the business portal gives them.
     * Dates are Excel's numbers of days, as in the real file.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: float, 4: float}>  $lines  date and time, details, receipt, amount (+ in, - out), running balance
     */
    protected function mpesaRows(array $lines, string $shortcode = '5550123'): array
    {
        $rows = [['START_DATE', 'END_TIME', 'SHORTCODE', 'BUSINESS_NAME', 'PAID_IN', 'PAID_OUT', 'DETAILS', 'AVAILABLE_BALANCE',
            'RUNNING_BALANCE', 'RECEIPT', 'SUBSCRIBER_ID', 'ACCOUNT_TYPE_ID', 'ACCOUNT_TYPE_DESCRIPTION']];

        foreach ($lines as [$moment, $details, $receipt, $amount, $running]) {
            $serial = round(25569 + strtotime($moment.' UTC') / 86400, 6);
            $rows[] = [$serial, $serial, $shortcode, $shortcode.' - SADAKA - KANISA LA MFANO', $amount > 0 ? $amount : 0, $amount < 0 ? -$amount : 0,
                $details, $running, $running, $receipt, '201000000000000001', 10022, 'Merchant Account'];
        }

        return $rows;
    }

    /** Rows as a CSV file, which is how some banks give a statement. */
    protected function csv(array $rows): string
    {
        $path = $this->statementPath('csv');
        $file = fopen($path, 'w');
        foreach ($rows as $row) {
            fputcsv($file, $row, ',', '"', '');
        }
        fclose($file);

        return $path;
    }

    /**
     * A statement of a bank whose layout Ghala does not know by itself: its own
     * headings, the newest line first, amounts written with commas.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: float}>  $lines  oldest first: date, narrative, cheque or reference number, amount (+ in, - out)
     */
    protected function otherBankRows(array $lines, float $opening = 0): array
    {
        $rows = [];
        $balance = $opening;
        foreach ($lines as [$date, $narrative, $number, $amount]) {
            $balance = round($balance + $amount, 2);
            $rows[] = [date('d/m/Y', strtotime($date)), $narrative, $number, $amount < 0 ? number_format(-$amount, 2) : '', $amount > 0 ? number_format($amount, 2) : '', number_format($balance, 2)];
        }

        return [['BENKI YA MFANO', '', '', '', '', ''], ['Account statement', '', '', '', '', ''],
            ['Txn Date', 'Narrative', 'Cheque No', 'Withdrawals', 'Deposits', 'Running Bal'], ...array_reverse($rows)];
    }

    protected function xlsx(array $rows): string
    {
        $path = $this->statementPath('xlsx');
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return $path;
    }

    /**
     * The same rows as an old Excel workbook (.xls, Excel 97 to 2003), which is
     * how M-Pesa gives its statement: the smallest workbook Excel would open,
     * with one sheet. Text goes to the workbook's table of texts; a whole
     * number is kept packed and any other number in full, as Excel does.
     */
    protected function xls(array $rows): string
    {
        $record = fn (int $id, string $data) => pack('vv', $id, strlen($data)).$data;
        $texts = [];
        $cells = '';

        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                if (is_string($value)) {
                    $texts[$value] ??= count($texts);
                    $cells .= $record(0x00FD, pack('vvvV', $r, $c, 0, $texts[$value]));
                } elseif (is_int($value) && abs($value) < 0x1FFFFFFF) {
                    $cells .= $record(0x027E, pack('vvvV', $r, $c, 0, (($value << 2) | 2) & 0xFFFFFFFF));
                } else {
                    $cells .= $record(0x0203, pack('vvve', $r, $c, 0, (float) $value));
                }
            }
        }

        $table = pack('VV', count($texts), count($texts));
        foreach (array_keys($texts) as $text) {
            // a text with letters outside the plain alphabet is kept two bytes a letter
            $wide = ! mb_check_encoding($text, 'ASCII');
            $table .= $wide
                ? pack('vC', mb_strlen($text), 1).mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')
                : pack('vC', strlen($text), 0).$text;
        }

        $bof = fn (int $type) => $record(0x0809, pack('vvvvVV', 0x0600, $type, 0x0DBB, 0x07CC, 0, 6));
        $name = 'Sheet1';
        $sst = $record(0x00FC, $table);
        $eof = $record(0x000A, '');
        $boundSize = 4 + 8 + strlen($name);
        $sheetAt = strlen($bof(5)) + $boundSize + strlen($sst) + strlen($eof);
        $book = $bof(5).$record(0x0085, pack('VCCCC', $sheetAt, 0, 0, strlen($name), 0).$name).$sst.$eof
            .$bof(0x10).$cells.$eof;

        // the container: a header, one sector for the table of sectors, one for the directory, then the workbook
        $size = strlen($book);
        $book = str_pad($book, max(4096, (int) ceil($size / 512) * 512), "\0");
        $sectors = intdiv(strlen($book), 512);
        $size = max($size, 4096);

        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 16)
            .pack('vvvvv', 0x003E, 3, 0xFFFE, 9, 6).str_repeat("\0", 6)
            .pack('VVVVVVVVV', 0, 1, 1, 0, 4096, 0xFFFFFFFE, 0, 0xFFFFFFFE, 0)
            .pack('V', 0).str_repeat("\xFF", 108 * 4);

        $fat = pack('VV', 0xFFFFFFFD, 0xFFFFFFFE);
        for ($i = 0; $i < $sectors; $i++) {
            $fat .= pack('V', $i === $sectors - 1 ? 0xFFFFFFFE : $i + 3);
        }
        $fat = str_pad($fat, 512, "\xFF");

        $entry = function (string $name, int $type, int $start, int $size): string {
            $wide = mb_convert_encoding($name, 'UTF-16LE', 'ASCII')."\0\0";

            return str_pad($wide, 64, "\0").pack('vCC', strlen($wide), $type, 1).pack('VVV', 0xFFFFFFFF, 0xFFFFFFFF, 0xFFFFFFFF)
                .str_repeat("\0", 36).pack('VVV', $start, $size, 0);
        };
        $directory = $entry('Root Entry', 5, 0xFFFFFFFE, 0).$entry('Workbook', 2, 2, $size);
        $directory = str_pad($directory, 512, "\0");

        $path = $this->statementPath('xls');
        file_put_contents($path, $header.$fat.$directory.$book);

        return $path;
    }
}
