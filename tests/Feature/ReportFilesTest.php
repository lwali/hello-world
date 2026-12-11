<?php

namespace Tests\Feature;

use App\Reports\Document;
use App\Reports\ExcelFile;
use App\Reports\PdfFile;
use App\Reports\Table;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * The two files a report is written to: a long list goes over several PDF
 * pages with nothing lost, and the Excel file keeps amounts as numbers and
 * dates as dates.
 */
class ReportFilesTest extends TestCase
{
    private function document(int $rows): Document
    {
        $document = new Document('Daily collection', 'Kanisa la Mfano', '1 Jan 2027 to 31 Jan 2027', 'TZS');
        $table = $document->table('Receipts', 'A note under the table.')
            ->column('Receipt')->column('Date', Table::DATE)->column('Giver')->column('Amount', Table::MONEY)->column('Lines', Table::NUMBER);
        $table->section('January');
        for ($i = 1; $i <= $rows; $i++) {
            $table->row([sprintf('REC-2027-%06d', $i), '2027-01-02', 'Mwanaidi (Mama Neema) Kristófer', 1250.5 * $i, $i]);
        }
        $table->total(['Total', null, '', 1250.5 * $rows * ($rows + 1) / 2, $rows]);
        $document->note('Every receipt of the period.');

        return $document;
    }

    public function test_a_long_report_goes_over_several_pdf_pages(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        PdfFile::write($this->document(400), $path, 'Kanisa la Mfano');
        $pdf = file_get_contents($path);
        unlink($path);

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertSame(1, preg_match('/\/Type \/Pages \/Kids \[[^\]]+\] \/Count (\d+)/', $pdf, $m));
        $this->assertGreaterThan(5, (int) $m[1]);
        $this->assertSame((int) $m[1], preg_match_all('/\/Type \/Page /', $pdf));

        // every receipt is on a page, and the cross-reference table points at each object
        $text = '';
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $text .= gzuncompress($stream);
        }
        $this->assertSame(400, preg_match_all('/\(REC-2027-\d{6}\) Tj/', $text));
        $this->assertStringContainsString('Page 1 of '.$m[1].')', $text);
        $this->assertStringContainsString('(Mwanaidi \\(Mama Neema\\) Krist'."\xF3".'fer) Tj', $text, 'Brackets are escaped and accents kept.');

        preg_match('/startxref\n(\d+)/', $pdf, $x);
        $this->assertSame('xref', substr($pdf, (int) $x[1], 4));
        preg_match_all('/^(\d{10}) 00000 n /m', $pdf, $offsets);
        foreach ($offsets[1] as $n => $offset) {
            $this->assertMatchesRegularExpression('/^'.($n + 1).' 0 obj/', substr($pdf, (int) $offset, 12));
        }
    }

    public function test_the_excel_file_keeps_numbers_and_dates(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        ExcelFile::write($this->document(3), $path);

        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $this->assertSame('Receipts', $sheet->getName());
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($path);

        $this->assertSame('Daily collection', $rows[0][0]);
        $first = collect($rows)->first(fn ($r) => ($r[0] ?? '') === 'REC-2027-000001');
        $this->assertInstanceOf(\DateTimeInterface::class, $first[1]);
        $this->assertSame('2027-01-02', $first[1]->format('Y-m-d'));
        $this->assertSame(1250.5, $first[3]);
        $this->assertSame(1, $first[4]);
        $total = collect($rows)->first(fn ($r) => ($r[0] ?? '') === 'Total');
        $this->assertSame(7503.0, (float) $total[3]);
    }
}
