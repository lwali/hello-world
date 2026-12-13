<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __($title ?? '') }} · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-100 text-slate-900 antialiased">
    <header class="print:hidden flex flex-wrap items-center justify-between gap-3 bg-teal-800 px-4 py-3 text-white">
        <div>
            <span class="text-lg font-semibold">{{ config('app.name') }}</span>
            @if ($churchName)
                <span class="ml-3 text-teal-100" data-test="church-name">{{ $churchName }}</span>
            @endif
        </div>
        <div class="flex items-center gap-4 text-sm">
            <span>{{ $frameUser->full_name }}</span>
            @include('layouts.language')
            <a href="{{ route('church.choose') }}" class="underline">{{ __('Change church') }}</a>
            <a href="{{ route('password.change') }}" class="underline">{{ __('Password') }}</a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="underline">{{ __('Sign out') }}</button>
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

    @if ($smsCredit && $smsCredit->is_low)
        <p class="bg-amber-100 px-4 py-2 text-sm text-amber-900" role="status" data-test="banner-sms-low">
            {{ __('SMS credit is low: :count left. Messages stop going out when it reaches zero.', ['count' => number_format($smsCredit->balance)]) }}
        </p>
    @endif

    @if ($whatsappCredit && $whatsappCredit->is_low)
        <p class="bg-amber-100 px-4 py-2 text-sm text-amber-900" role="status" data-test="banner-whatsapp-low">
            {{ __('WhatsApp units are low: :count left. Ask the platform for more.', ['count' => number_format($whatsappCredit->balance)]) }}
        </p>
    @endif

    {{-- An invoice from the platform is waiting (shown to those who may see the church's billing). --}}
    @if ($billing)
        <p class="{{ $billing->overdue ? 'bg-red-100 text-red-900' : 'bg-sky-100 text-sky-900' }} px-4 py-2 text-sm" role="status" data-test="banner-invoice">
            {{ $billing->overdue
                ? __('An invoice from the platform is overdue: :currency :amount.', ['currency' => trim($billing->currency_code), 'amount' => number_format((float) $billing->amount_due)])
                : __('An invoice from the platform is waiting: :currency :amount, due :date.', ['currency' => trim($billing->currency_code), 'amount' => number_format((float) $billing->amount_due), 'date' => \App\Support\Labels::day($billing->next_due_on)]) }}
            <a href="{{ route('billing') }}" class="underline">{{ __('See the invoice') }}</a>
        </p>
    @endif

    {{-- Another church waits for this one's part in a membership transfer (shown to those who keep the roll). --}}
    @if ($transfersWaiting > 0)
        <p class="bg-sky-100 px-4 py-2 text-sm text-sky-900" role="status" data-test="banner-transfers">
            {{ trans_choice('A membership transfer is waiting for this church.|:count membership transfers are waiting for this church.', $transfersWaiting, ['count' => $transfersWaiting]) }}
            <a href="{{ route('member-transfers') }}" class="underline">{{ __('See the transfers') }}</a>
        </p>
    @endif

    <div class="mx-auto flex max-w-7xl flex-col gap-6 p-4 md:flex-row">
        <nav class="print:hidden md:w-60 md:shrink-0" aria-label="{{ __('Main menu') }}">
            <ul class="rounded-lg bg-white p-2 shadow">
                @foreach ($menu as $item)
                    <li>
                        @if ($item['route'] ?? null)
                            <a href="{{ route($item['route']) }}"
                               class="block rounded px-3 py-2 hover:bg-slate-100 {{ request()->routeIs($item['active'] ?? $item['route']) ? 'bg-slate-100 font-medium' : '' }}">{{ __($item['label']) }}</a>
                        @else
                            <span class="flex items-center justify-between rounded px-3 py-2 text-slate-500" title="{{ __('This screen is built in Phase :phase', ['phase' => $item['phase']]) }}">
                                {{ __($item['label']) }}
                                <span class="rounded bg-slate-100 px-1.5 text-xs">{{ __('Phase :phase', ['phase' => $item['phase']]) }}</span>
                            </span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </nav>

        <main class="min-w-0 flex-1">
            @if (session('status'))
                <p class="mb-4 rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-900" role="status">{{ session('status') }}</p>
            @endif
            {{ $slot }}
        </main>
    </div>
</body>
</html>
