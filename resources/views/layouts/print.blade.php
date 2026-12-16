<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($title ?? 'Receipts') }} · {{ config('app.name') }}</title>
    {{-- Paper receipts for a thermal printer (80 mm roll). Kept free of the app's styles so it prints the same everywhere. --}}
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #e2e8f0; color: #000; font-family: Arial, Helvetica, sans-serif; font-size: 12px; line-height: 1.35; }
        .bar { display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 10px 16px; background: #115e59; color: #fff; font-size: 14px; }
        .bar button { padding: 6px 14px; border: 0; border-radius: 6px; background: #fff; color: #115e59; font-weight: 600; cursor: pointer; }
        .slip { width: 72mm; margin: 12px auto; padding: 4mm 3mm; background: #fff; page-break-after: always; break-after: page; }
        .slip:last-child { page-break-after: auto; break-after: auto; }
        .church { padding-bottom: 1.5mm; border-bottom: 2px solid #000; text-align: center; font-size: 17px; font-weight: 700; }
        .heading { margin: 3.5mm 0; text-align: center; font-size: 16px; font-weight: 700; line-height: 1.4; }
        .logo { display: block; width: 25mm; margin: 0 auto; }
        .copy { margin: 0 0 3mm; border: 1px solid #000; padding: 1mm; text-align: center; font-weight: 700; letter-spacing: 1px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; vertical-align: top; font-size: 11px; font-weight: 700; }
        /* the shaded boxes are part of the receipt, so the browser is asked to print them too */
        .about, .shares thead th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .about { border: 1px solid #ccc; border-radius: 3px; border-collapse: separate; border-spacing: 0; padding: 1mm; background: #f3f3f3; }
        .about th, .about td { padding: 0.7mm 0.5mm; }
        .about th { width: 41%; white-space: nowrap; }
        .about td { overflow-wrap: anywhere; }
        .title { margin: 4mm 0; font-size: 11px; font-weight: 700; }
        .shares th, .shares td { border: 1px solid #bbb; padding: 0.9mm 0.8mm; }
        .shares thead th { background: #eee; }
        .shares th:first-child { width: 9mm; }
        .shares th:last-child { width: 23mm; }
        .shares td.amount { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .footer { margin-top: 3mm; text-align: center; font-size: 10.5px; }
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
