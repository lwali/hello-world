<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($title ?? '') }} · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-100 text-slate-900 antialiased">
    <main class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-10">
        <p class="mb-6 text-center text-3xl font-bold tracking-tight text-teal-800">{{ config('app.name') }}</p>
        <div class="rounded-md border border-slate-300 bg-white p-6 shadow-sm">
            @if (session('status'))
                <p class="mb-4 rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-900" role="status">{{ session('status') }}</p>
            @endif
            {{ $slot }}
        </div>
        <div class="mt-4 flex justify-center text-sm text-slate-600">@include('layouts.language')</div>
    </main>
</body>
</html>
