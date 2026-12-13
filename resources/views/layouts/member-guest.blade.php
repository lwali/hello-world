<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('layouts.member-head')
</head>
<body class="min-h-screen bg-slate-100 text-slate-900 antialiased">
    <main class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-8">
        <p class="mb-1 text-center text-3xl font-bold tracking-tight text-teal-800">{{ config('app.name') }}</p>
        <p class="mb-6 text-center text-sm text-slate-600">{{ __('Your giving at your church') }}</p>
        <div class="rounded-md border border-slate-300 bg-white p-5 shadow-sm">
            @if (session('status'))
                <p class="mb-4 rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-900" role="status" data-test="status">{{ session('status') }}</p>
            @endif
            {{ $slot }}
        </div>
        <div class="mt-4 flex justify-center text-sm text-slate-600">@include('layouts.language')</div>
    </main>
</body>
</html>
