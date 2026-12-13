<div>
    <p class="text-sm"><a class="link" href="{{ route('platform.churches') }}">{{ __('Churches and subscriptions') }}</a></p>
    <h1 class="h1 mb-1">{{ __('Server check') }}</h1>
    <p class="hint mb-4">{{ __('What this server needs before live churches work on it. Everything should be green on the live server; a development computer shows several in red.') }}</p>

    <section class="card">
        <table class="tbl">
            <thead><tr><th>{{ __('Check') }}</th><th>{{ __('Result') }}</th><th>{{ __('Found') }}</th><th>{{ __('What to do') }}</th></tr></thead>
            <tbody>
                @foreach ($checks as $check)
                    <tr data-test="check-{{ $loop->index }}">
                        <td class="whitespace-nowrap font-medium">{{ $check['check'] }}</td>
                        <td><span class="{{ $check['ok'] ? 'badge-green' : 'badge-red' }}">{{ $check['ok'] ? __('Ready') : __('Not ready') }}</span></td>
                        <td class="break-all text-slate-600">{{ $check['found'] }}</td>
                        <td class="text-slate-600">{{ $check['ok'] ? '' : $check['fix'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="hint mt-3">{{ __('The same checks run from the server\'s command line with: php artisan go-live:check') }}</p>
    </section>
</div>
