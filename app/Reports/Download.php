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

        // in the app's own storage, not the system's temporary folder: some servers give the app none it may write to
        $folder = storage_path('app/reports');
        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }
        $path = $folder.DIRECTORY_SEPARATOR.Str::uuid().'.'.$format;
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
