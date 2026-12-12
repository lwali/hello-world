@use('App\Support\Labels')
<div class="space-y-4">
    <h1 class="h1">{{ __('Pledges') }}</h1>

    <x-notice :notice="$notice" />

    @if ($campaignId || $pledgeId)
        <form wire:submit="save" class="card space-y-4" data-test="pledge-form">
            <h2 class="h2">{{ $pledgeId ? __('Change my pledge') : __('Pledge to :campaign', ['campaign' => $campaign?->name]) }}</h2>
            <div>
                <label for="p-amount" class="label">{{ __('Amount') }} ({{ $frame->currency_code }})</label>
                <input id="p-amount" type="text" inputmode="decimal" class="field text-right tabular-nums" wire:model="amount" required>
                @error('amount') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="p-frequency" class="label">{{ __('How I will give it') }}</label>
                <select id="p-frequency" class="field" wire:model="frequency">
                    @foreach (Labels::all('PLEDGE_FREQUENCY') as $code => $text) <option value="{{ $code }}">{{ $text }}</option> @endforeach
                </select>
            </div>
            <div>
                <label for="p-due" class="label">{{ __('To be given in full by (if you wish)') }}</label>
                <input id="p-due" type="date" class="field" wire:model="dueDate" min="{{ $frame->today }}">
                @error('dueDate') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            @if ($campaign && $campaign->pledge_open_days > 0)
                <p class="text-xs text-slate-500">{{ trans_choice('You can change or withdraw it here for :count day, unless the office confirms it or a gift is recorded against it sooner.|You can change or withdraw it here for :count days, unless the office confirms it or a gift is recorded against it sooner.', $campaign->pledge_open_days, ['count' => $campaign->pledge_open_days]) }}</p>
            @endif
            <div class="flex gap-2">
                <button type="submit" class="btn flex-1" wire:loading.attr="disabled">{{ __('Save') }}</button>
                <button type="button" class="btn-light flex-1" wire:click="close">{{ __('Cancel') }}</button>
            </div>
        </form>
    @endif

    <section class="card">
        <h2 class="h2">{{ __('My pledges') }}</h2>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($pledges as $pledge)
                @php $share = $pledge->pledged > 0 ? min(100, round(100 * $pledge->paid / $pledge->pledged)) : 0; @endphp
                <li class="py-3 {{ $pledge->status === 'cancelled' ? 'text-slate-400' : '' }}" wire:key="p-{{ $pledge->pledge_id }}">
                    <div class="flex items-start justify-between gap-3">
                        <p class="font-medium">{{ $pledge->campaign }}</p>
                        <span class="{{ ['active' => 'badge-amber', 'fulfilled' => 'badge-green'][$pledge->status] ?? 'badge' }}">{{ Labels::of('PLEDGE_STATUS', $pledge->status) }}</span>
                    </div>
                    <p class="tabular-nums">{{ __('Pledged :pledged, given so far :paid, still to give :left', ['pledged' => Labels::money($pledge->pledged), 'paid' => Labels::money($pledge->paid), 'left' => Labels::money(max(0, (float) $pledge->outstanding))]) }}</p>
                    <p class="text-xs text-slate-500">{{ Labels::of('PLEDGE_FREQUENCY', $pledge->frequency) ?? $pledge->frequency }}@if ($pledge->due_date), {{ __('by :date', ['date' => Labels::day($pledge->due_date)]) }}@endif</p>
                    @if ($pledge->status !== 'cancelled')
                        <div class="mt-1 h-2 rounded bg-slate-100" role="img" aria-label="{{ __(':percent% given', ['percent' => $share]) }}"><div class="h-2 rounded bg-teal-600" style="width: {{ $share }}%"></div></div>
                    @endif
                    @if ($pledge->status === 'active')
                        @if (! $pledge->locked && $canSend)
                            <p class="mt-2 flex items-center gap-4">
                                <button type="button" class="link" wire:click="change('{{ $pledge->pledge_id }}')">{{ __('Change') }}</button>
                                <button type="button" class="text-red-700 underline" wire:click="withdraw('{{ $pledge->pledge_id }}')" wire:confirm="{{ __('Withdraw this pledge?') }}">{{ __('Withdraw') }}</button>
                                @if ($pledge->open_until) <span class="text-xs text-slate-500">{{ __('until :when', ['when' => Labels::time($pledge->open_until, $frame->timezone)]) }}</span> @endif
                            </p>
                        @else
                            <p class="mt-2 text-xs text-slate-500">{{ __('To change this pledge, ask the treasury office.') }} <a class="link" href="{{ route('member.chat') }}">{{ __('Open the chat') }}</a></p>
                        @endif
                    @endif
                </li>
            @empty
                <li class="py-2 text-slate-600">{{ __('You have no pledge yet.') }}</li>
            @endforelse
        </ul>
    </section>

    @if ($campaigns->isNotEmpty() && $canSend)
        <section class="card">
            <h2 class="h2">{{ __('Campaigns you can pledge to') }}</h2>
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
                @foreach ($campaigns as $row)
                    <li class="flex items-center justify-between gap-3 py-3" wire:key="c-{{ $row->campaign_id }}">
                        <span><span class="font-medium">{{ $row->name }}</span>
                            <span class="block text-xs text-slate-500">{{ Labels::local(__($row->category_name), $row->category_name_local) }}@if ($row->end_date) · {{ __('until :when', ['when' => Labels::day($row->end_date)]) }}@endif</span></span>
                        <button type="button" class="btn" wire:click="start('{{ $row->campaign_id }}')">{{ __('Pledge') }}</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
