<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('layouts.member-head')
</head>
@php
    $tabs = [
        ['member.home', 'Home', 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z', null],
        ['member.give', 'Give', 'M12 5v14M5 12h14', null],
        ['member.giving', 'My giving', 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6', null],
        ['member.pledges', 'Pledges', 'M12 21s-7-4.5-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 11c0 5.5-7 10-7 10z', null],
        ['member.chat', 'Chat', 'M4 5h16v11H8l-4 4z', (int) $frame->unread_messages],
    ];
@endphp
<body class="min-h-screen bg-slate-100 text-slate-900 antialiased">
    <header class="sticky top-0 z-10 flex items-center justify-between gap-3 bg-teal-800 px-4 py-3 text-white" style="padding-top: max(0.75rem, env(safe-area-inset-top))">
        <div class="min-w-0">
            <p class="truncate text-base font-semibold" data-test="church-name">{{ $frame->church_name }}</p>
            <p class="truncate text-xs text-teal-100">{{ $frame->person_name }}@if ($frame->member_number) · {{ $frame->member_number }}@endif</p>
        </div>
        <a href="{{ route('member.me') }}" class="shrink-0 rounded-full border border-teal-200 px-3 py-1 text-sm font-medium transition-colors hover:bg-teal-700 {{ request()->routeIs('member.me') ? 'bg-white text-teal-900 hover:bg-white' : '' }}">{{ __('More') }}</a>
    </header>

    {{-- Subscription lapsed: the database already refuses what a member sends; this tells them why. --}}
    @if ($frame->access !== 'full')
        <p class="bg-amber-100 px-4 py-2 text-sm text-amber-900" role="alert" data-test="banner-read-only">
            {{ __('You can look at your giving, but nothing can be sent to the church from here for now. Please ask the church office.') }}
        </p>
    @endif

    <main class="mx-auto max-w-xl px-3 pb-28 pt-4">
        @if (session('status'))
            <p class="mb-4 rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-900" role="status" data-test="status">{{ session('status') }}</p>
        @endif
        {{ $slot }}
    </main>

    <nav class="fixed inset-x-0 bottom-0 z-10 border-t border-slate-300 bg-white" aria-label="{{ __('Main menu') }}" style="padding-bottom: env(safe-area-inset-bottom)">
        <ul class="mx-auto flex max-w-xl">
            @foreach ($tabs as [$route, $label, $icon, $count])
                <li class="flex-1">
                    <a href="{{ route($route) }}" @if (request()->routeIs($route)) aria-current="page" @endif
                       class="relative flex flex-col items-center gap-0.5 border-t-2 px-1 py-2 text-xs transition-colors hover:bg-slate-50 hover:text-teal-800 {{ request()->routeIs($route) ? 'border-teal-700 font-semibold text-teal-800' : 'border-transparent text-slate-600' }}">
                        <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
                        <span>{{ __($label) }}</span>
                        @if ($count)
                            <span class="absolute right-1/4 top-1 rounded-full bg-red-600 px-1.5 text-[10px] font-semibold leading-4 text-white" data-test="unread">{{ $count }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
</body>
</html>
