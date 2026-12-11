<?php

namespace App\Reports;

use App\Support\Labels;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Hands a report to the browser as an Excel workbook or a PDF. */
final class Download
{
    public const FORMATS = ['xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'];

    public static function respond(Document $document, string $format, string $name, string $timezone = 'UTC'): BinaryFileResponse
    {
        abort_unless(isset(self::FORMATS[$format]), 404);

        $path = tempnam(sys_get_temp_dir(), 'report');
        if ($format === 'pdf') {
            PdfFile::write($document, $path, __(':church. Produced :when.', [
                'church' => $document->church, 'when' => Labels::time(now()->toIso8601String(), $timezone),
            ]));
        } else {
            ExcelFile::write($document, $path);
        }

        return response()->download($path, Str::slug($name).'.'.$format, ['Content-Type' => self::FORMATS[$format]])
            ->deleteFileAfterSend();
    }
}
