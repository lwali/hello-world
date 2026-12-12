<?php

namespace App\Reports;

/**
 * A report as a PDF, written here without any package: A4 pages (on their
 * side when a table is wide), the report's title, church and period on the
 * first page, each table with its headings repeated on every page, and the
 * page number at the foot.
 *
 * It uses the two fonts every PDF reader has (Helvetica and Helvetica Bold),
 * so nothing is embedded and a year of receipts is written in a moment.
 * Letters outside Western European writing are shown as "?".
 */
final class PdfFile
{
    private const MARGIN = 34.0;

    /** Helvetica's widths for the characters 32 to 126, in thousandths of the font size. */
    private const WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    private float $width;

    private float $height;

    private float $y = 0.0;

    /** @var list<string> the drawing of each page */
    private array $pages = [];

    private string $page = '';

    private function __construct(private Document $document, private string $footer)
    {
        [$this->width, $this->height] = $document->isWide() ? [841.89, 595.28] : [595.28, 841.89];
    }

    public static function write(Document $document, string $path, string $footer = ''): void
    {
        file_put_contents($path, (new self($document, $footer))->build());
    }

    private function build(): string
    {
        $this->newPage();
        $this->text($this->document->title, self::MARGIN, 15, true);
        $this->y -= 18;
        foreach (array_merge([$this->document->church, $this->document->period], $this->document->lines) as $line) {
            if ($line !== '') {
                $this->text($line, self::MARGIN, 9.5);
                $this->y -= 12.5;
            }
        }
        $this->y -= 4;

        foreach ($this->document->tables as $table) {
            $this->table($table);
        }

        foreach ($this->document->notes as $note) {
            $this->paragraph($note);
        }

        $this->pages[] = $this->page;

        return $this->file();
    }

    // ---- laying out ---------------------------------------------------------------

    private function newPage(): void
    {
        if ($this->page !== '') {
            $this->pages[] = $this->page;
        }
        $this->page = '';
        $this->y = $this->height - self::MARGIN - 12;
    }

    private function table(Table $table): void
    {
        $count = count($table->columns);
        if ($count === 0) {
            return;
        }

        $size = $count > 11 ? 6.5 : ($count > 8 ? 7.2 : 8.0);
        $pad = 3.0;
        $room = $this->width - 2 * self::MARGIN;

        // what each column would like, and what it gets
        $wish = [];
        foreach ($table->columns as $at => $column) {
            $longest = 0.0;
            foreach (preg_split('/\s+/', $column['label']) as $word) {
                $longest = max($longest, self::measure($word, $size, true));
            }
            $natural = self::measure($column['label'], $size, true);
            foreach (array_slice($table->rows, 0, 400) as $row) {
                if ($row['style'] !== 'section') {
                    $shown = Table::show($row['cells'][$at] ?? '', $column['type']);
                    $natural = max($natural, self::measure($shown, $size, $row['style'] === 'total'));
                    // a number or a code is one word: it is not broken over two lines while there is room
                    if ($column['type'] === Table::TEXT && $shown !== '') {
                        $longest = max($longest, min(110, max(array_map(fn ($word) => self::measure($word, $size), preg_split('/\s+/', $shown)))));
                    }
                }
            }
            $isText = $column['type'] === Table::TEXT;
            $wish[$at] = ['least' => ($isText ? min(max($longest, 36), $natural) : $natural) + 2 * $pad, 'most' => ($isText ? min($natural, 190) : $natural) + 2 * $pad];
        }
        $least = array_sum(array_column($wish, 'least'));
        $most = array_sum(array_column($wish, 'most'));
        $widths = [];
        foreach ($wish as $at => $w) {
            $widths[$at] = match (true) {
                $most <= $room => $w['most'],
                $least >= $room => $w['least'] * $room / $least,
                default => $w['least'] + ($w['most'] - $w['least']) * ($room - $least) / ($most - $least),
            };
        }
        $line = $size + 2.4;

        if ($table->heading !== '') {
            $this->need($line * 4 + 20);
            $this->y -= 8;
            $this->text($table->heading, self::MARGIN, 10.5, true);
            $this->y -= 14;
        }

        $header = function () use ($table, $widths, $size, $pad, $line) {
            $cells = [];
            $lines = 1;
            foreach ($table->columns as $at => $column) {
                $cells[$at] = self::wrap($column['label'], $widths[$at] - 2 * $pad, $size, true);
                $lines = max($lines, count($cells[$at]));
            }
            $height = $lines * $line + 4;
            $this->fill(self::MARGIN, $this->y - $height + $size, array_sum($widths), $height, 0.89);
            $x = self::MARGIN;
            foreach ($table->columns as $at => $column) {
                foreach ($cells[$at] as $n => $part) {
                    $this->cell($part, $x, $widths[$at], $pad, $size, true, $column['type'] !== Table::TEXT && $column['type'] !== Table::DATE, $n * $line);
                }
                $x += $widths[$at];
            }
            $this->y -= $height;
        };

        $this->need($line * 3 + 10);
        $header();

        foreach ($table->rows as $row) {
            $bold = $row['style'] !== null;

            if ($row['style'] === 'section') {
                if ($this->need($line + 6)) {
                    $header();
                }
                $this->fill(self::MARGIN, $this->y - $line - 3 + $size, array_sum($widths), $line + 3, 0.95);
                $this->text((string) ($row['cells'][0] ?? ''), self::MARGIN + $pad, $size, true);
                $this->y -= $line + 3;

                continue;
            }

            $cells = [];
            $lines = 1;
            foreach ($table->columns as $at => $column) {
                $shown = Table::show($row['cells'][$at] ?? '', $column['type']);
                $cells[$at] = $column['type'] === Table::TEXT ? self::wrap($shown, $widths[$at] - 2 * $pad, $size, $bold) : [$shown];
                $lines = max($lines, count($cells[$at]));
            }
            $height = $lines * $line + 2;

            if ($this->need($height)) {
                $header();
            }
            if ($row['style'] === 'total') {
                $this->rule(self::MARGIN, $this->y + $size, array_sum($widths), 0.6);
            }
            $x = self::MARGIN;
            foreach ($table->columns as $at => $column) {
                foreach ($cells[$at] as $n => $part) {
                    $this->cell($part, $x, $widths[$at], $pad, $size, $bold, $column['type'] === Table::MONEY || $column['type'] === Table::NUMBER, $n * $line);
                }
                $x += $widths[$at];
            }
            $this->y -= $height;
            if ($row['style'] !== 'total') {
                $this->rule(self::MARGIN, $this->y + $size - 0.5, array_sum($widths), 0.2, 0.8);
            }
        }

        $this->y -= 4;
        if ($table->note !== null && $table->note !== '') {
            $this->paragraph($table->note);
        }
    }

    private function paragraph(string $text): void
    {
        foreach (self::wrap($text, $this->width - 2 * self::MARGIN, 8, false) as $part) {
            $this->need(11);
            $this->text($part, self::MARGIN, 8);
            $this->y -= 10.5;
        }
        $this->y -= 3;
    }

    /** Start a new page when there is not that much room left. True when it did. */
    private function need(float $height): bool
    {
        if ($this->y - $height < self::MARGIN + 14) {
            $this->newPage();

            return true;
        }

        return false;
    }

    // ---- drawing ------------------------------------------------------------------

    private function cell(string $text, float $x, float $width, float $pad, float $size, bool $bold, bool $right, float $down): void
    {
        $at = $right ? $x + $width - $pad - self::measure($text, $size, $bold) : $x + $pad;
        $this->text($text, $at, $size, $bold, $down);
    }

    private function text(string $text, float $x, float $size, bool $bold = false, float $down = 0.0): void
    {
        if ($text === '') {
            return;
        }
        $this->page .= sprintf("BT /F%d %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 2 : 1, $size, $x, $this->y - $down, self::escape($text));
    }

    private function fill(float $x, float $y, float $width, float $height, float $grey): void
    {
        $this->page .= sprintf("%.2F g %.2F %.2F %.2F %.2F re f 0 g\n", $grey, $x, $y, $width, $height);
    }

    private function rule(float $x, float $y, float $width, float $thick, float $grey = 0.0): void
    {
        $this->page .= sprintf("%.2F G %.2F w %.2F %.2F m %.2F %.2F l S 0 G\n", $grey, $thick, $x, $y, $x + $width, $y);
    }

    // ---- text ---------------------------------------------------------------------

    /** The text in the PDF's own letters (Windows-1252); anything else becomes "?". */
    private static function latin(string $text): string
    {
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        $text = strtr($text, ["\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{00A0}" => ' ']);

        return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }

    private static function escape(string $text): string
    {
        return strtr(self::latin($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    private static function measure(string $text, float $size, bool $bold = false): float
    {
        $total = 0;
        $text = self::latin($text);
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $code = ord($text[$i]);
            $total += $code >= 32 && $code <= 126 ? self::WIDTHS[$code - 32] : 556;
        }
        // the bold face is a little wider for letters; figures are the same width in both
        if ($bold && preg_match('/[A-Za-z]/', $text)) {
            $total *= 1.07;
        }

        return $total * $size / 1000;
    }

    /** @return list<string> the text in lines no wider than the room given */
    private static function wrap(string $text, float $room, float $size, bool $bold): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || self::measure($text, $size, $bold) <= $room) {
            return [$text];
        }

        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            // a word longer than the room is cut
            while (self::measure($word, $size, $bold) > $room && mb_strlen($word) > 1) {
                $fit = mb_strlen($word) - 1;
                while ($fit > 1 && self::measure(mb_substr($word, 0, $fit), $size, $bold) > $room) {
                    $fit--;
                }
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $lines[] = mb_substr($word, 0, $fit);
                $word = mb_substr($word, $fit);
            }
            $try = $line === '' ? $word : $line.' '.$word;
            if (self::measure($try, $size, $bold) <= $room) {
                $line = $try;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    // ---- the file -----------------------------------------------------------------

    private function file(): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $total = count($this->pages);

        foreach ($this->pages as $index => $drawing) {
            $foot = trim($this->footer.'    '.__('Page :page of :pages', ['page' => $index + 1, 'pages' => $total]));
            $drawing .= sprintf("BT /F1 7.00 Tf %.2F %.2F Td (%s) Tj ET\n", self::MARGIN, self::MARGIN - 8, self::escape($foot));
            $stream = function_exists('gzcompress') ? gzcompress($drawing) : $drawing;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';

            $pageId = 5 + $index * 2;
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $this->width, $this->height, $pageId + 1);
            $objects[$pageId + 1] = sprintf("<< /Length %d%s >>\nstream\n%s\nendstream", strlen($stream), $filter, $stream);
            $kids[] = "{$pageId} 0 R";
        }
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), $total);
        ksort($objects);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $start = strlen($out);
        $out .= sprintf("xref\n0 %d\n0000000000 65535 f \n", count($objects) + 1);
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out.sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, $start);
    }
}
