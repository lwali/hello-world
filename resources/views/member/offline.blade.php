<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#115e59">
    <title>{{ config('app.name') }}</title>
    {{-- no outside file: this page is shown when the phone has no connection --}}
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f1f5f9; color: #0f172a; font-family: system-ui, sans-serif; }
        main { max-width: 22rem; padding: 1.5rem; text-align: center; }
        h1 { color: #115e59; font-size: 1.5rem; margin: 0 0 1rem; }
        p { line-height: 1.5; margin: 0 0 0.75rem; }
        button { margin-top: 0.75rem; border: 0; border-radius: 0.375rem; background: #0f766e; color: #fff; font: inherit; font-weight: 500; padding: 0.6rem 1.25rem; }
    </style>
</head>
<body>
    <main>
        <h1>{{ config('app.name') }}</h1>
        <p lang="sw">Hakuna mtandao kwa sasa. Matoleo yako yataonekana ukipata mtandao tena.</p>
        <p lang="en">There is no connection right now. Your giving will show when you are back online.</p>
        <button type="button" onclick="location.reload()">Jaribu tena · Try again</button>
    </main>
</body>
</html>
