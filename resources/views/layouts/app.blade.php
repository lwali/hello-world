<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($title ?? '') }} · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-100 text-slate-900 antialiased">
    <header class="print:hidden flex flex-wrap items-center justify-between gap-3 border-b border-teal-950 bg-teal-800 px-4 py-2.5 text-white">
        <div>
            <a href="{{ route('home') }}" class="rounded text-lg font-bold tracking-tight hover:text-teal-100">{{ config('app.name') }}</a>
            @if ($churchName)
                <span class="ml-3 text-teal-100" data-test="church-name">{{ $churchName }}</span>
            @endif
        </div>
        <div class="flex items-center gap-2 text-sm">
            @include('layouts.notices')
            <span class="px-2 font-medium">{{ $frameUser->full_name }}</span>
            @include('layouts.language')
            <a href="{{ route('church.choose') }}" class="toplink">{{ __('Change church') }}</a>
            <a href="{{ route('password.change') }}" class="toplink">{{ __('Password') }}</a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="toplink">{{ __('Sign out') }}</button>
            </form>
        </div>
    </header>

    {{-- Subscription lapsed: the database already refuses the writes; this tells the user why. --}}
    @if ($access === 'read_only')
        <p class="bg-red-700 px-4 py-2 text-sm font-medium text-white" role="alert" data-test="banner-read-only">
            {{ __('This church\'s subscription has ended. Records can be read but nothing new can be entered until it is renewed.') }}
        </p>
    @elseif ($access === 'finish_only')
        <p class="bg-amber-500 px-4 py-2 text-sm font-medium text-slate-900" role="alert" data-test="banner-finish-only">
            {{ __('This church\'s subscription has ended. Work already started can still be finished for a short time; nothing new can be started until it is renewed.') }}
        </p>
    @endif

    <div class="mx-auto flex max-w-7xl flex-col gap-6 p-4 md:flex-row">
        <nav class="print:hidden md:w-60 md:shrink-0" aria-label="{{ __('Main menu') }}">
            {{-- related links sit under one heading; a heading shows only when the user sees a link of it --}}
            <div class="menu">
                @foreach (collect($menu)->groupBy(fn ($item) => $item['group'] ?? '') as $group => $items)
                    @if ($group !== '')
                        {{-- a click on the heading opens the group or folds it away; the group of the current screen is open --}}
                        <details class="menu-group" data-group="{{ $group }}"
                                 @if ($items->contains(fn ($item) => ($item['route'] ?? null) && request()->routeIs($item['active'] ?? $item['route']))) open @endif>
                        <summary class="menu-heading" data-test="menu-group">{{ __($group) }}</summary>
                    @endif
                    <ul>
                        @foreach ($items as $item)
                            <li>
                                @if ($item['route'] ?? null)
                                    <a href="{{ route($item['route']) }}"
                                       @if (request()->routeIs($item['active'] ?? $item['route'])) aria-current="page" @endif
                                       class="menu-item {{ request()->routeIs($item['active'] ?? $item['route']) ? 'menu-item-on' : '' }}">{{ __($item['label']) }}</a>
                                @else
                                    <span class="flex items-center justify-between rounded px-3 py-1.5 text-slate-500" title="{{ __('This screen is built in Phase :phase', ['phase' => $item['phase']]) }}">
                                        {{ __($item['label']) }}
                                        <span class="rounded bg-slate-100 px-1.5 text-xs">{{ __('Phase :phase', ['phase' => $item['phase']]) }}</span>
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($group !== '')
                        </details>
                    @endif
                @endforeach
            </div>
            {{-- Groups start folded. The ones a user opened stay open on this browser, and the group of the
                 current screen is always open. Run here, before the page is drawn, so the menu does not jump. --}}
            <script>
                (function () {
                    var key = 'ghala.menu.open', opened = [];
                    try { opened = JSON.parse(localStorage.getItem(key)) || []; } catch (e) {}
                    document.querySelectorAll('details.menu-group').forEach(function (group) {
                        var name = group.dataset.group;
                        if (opened.indexOf(name) > -1) {
                            group.open = true;
                        }
                        // only what the user does is remembered, not the group opened for the current screen
                        group.querySelector('summary').addEventListener('click', function () {
                            setTimeout(function () {
                                var at = opened.indexOf(name);
                                if (group.open && at < 0) { opened.push(name); }
                                if (! group.open && at > -1) { opened.splice(at, 1); }
                                try { localStorage.setItem(key, JSON.stringify(opened)); } catch (e) {}
                            }, 0);
                        });
                    });
                })();
            </script>
        </nav>

        <main class="min-w-0 flex-1">
            @if (session('status'))
                <p class="mb-4 rounded border border-teal-300 bg-teal-50 px-3 py-2 text-sm font-medium text-teal-900" role="status">{{ session('status') }}</p>
            @endif
            {{ $slot }}
        </main>
    </div>
</body>
</html>
