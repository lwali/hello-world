<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($title ?? 'Receipts') }} · {{ config('app.name') }}</title>
    {{-- Paper receipts for a thermal printer (80 mm roll). Kept free of the app's styles so it prints the same everywhere. --}}
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #e2e8f0; color: #000; font-family: "Segoe UI", Arial, sans-serif; font-size: 12px; line-height: 1.35; }
        .bar { display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 10px 16px; background: #115e59; color: #fff; font-size: 14px; }
        .bar button { padding: 6px 14px; border: 0; border-radius: 6px; background: #fff; color: #115e59; font-weight: 600; cursor: pointer; }
        .slip { width: 72mm; margin: 12px auto; padding: 4mm 3mm; background: #fff; page-break-after: always; break-after: page; }
        .slip:last-child { page-break-after: auto; break-after: auto; }
        .center { text-align: center; }
        .church { font-size: 14px; font-weight: 700; }
        .rule { margin: 2mm 0; border-top: 1px dashed #000; }
        .copy { margin: 1mm 0; border: 1px solid #000; padding: 1mm; text-align: center; font-weight: 700; letter-spacing: 1px; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 0.5mm 0; vertical-align: top; }
        td.amount { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .total td { border-top: 1px solid #000; padding-top: 1mm; font-size: 14px; font-weight: 700; }
        .small { font-size: 10.5px; }
        @media print {
            body { background: #fff; }
            .bar { display: none; }
            .slip { margin: 0; }
            @page { size: 80mm auto; margin: 0; }
        }
    </style>
</head>
<body>
    {{ $slot }}
</body>
</html>
