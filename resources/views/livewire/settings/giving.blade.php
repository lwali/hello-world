@use('App\Support\Labels')
@php
    $percent = fn ($value) => rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.').'%';
    $sharesLine = fn ($rows) => $rows->map(fn ($s) => $percent($s->percentage).' '.Labels::local($s->name, $s->name_local))->implode(', ');
@endphp
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Giving setup') }}</h1>
        <p class="hint">{{ __('The kinds of giving the church receives, its funds, and how each giving is shared out between funds. This decides how every receipt is recorded.') }}</p>
        @unless ($canChange) <p class="hint">{{ __('You can look at this setup. The church\'s Administrator changes it.') }}</p> @endunless
    </div>

    <x-notice :notice="$notice" />

    {{-- ---------------------------------------------------------------- a giving --}}
    @if ($panel === 'giving')
        <form wire:submit="saveGiving" class="card mb-4 space-y-4">
            <h2 class="h2">{{ $editing === 'new' ? __('Add a giving') : __('Change :name', ['name' => $g['name']]) }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Name" name="g.name" placeholder="Thanksgiving offering" />
                <x-input label="Name in the church's language" name="g.name_local" hint="Shown beside the name on receipts and messages. May be left empty." />
                @if ($editing === 'new')
                    <x-input label="Code" name="g.code" placeholder="THANKS" hint="A short word in capitals for reports. It cannot be changed later." />
                @else
                    <div><span class="label">{{ __('Code') }}</span><p class="text-sm">{{ $g['code'] }}</p></div>
                @endif
                <x-input label="Kind" name="g.kind" :options="Labels::GIVING_KIND" />
                <x-input label="Department (optional)" name="g.group_id" :options="$groups" empty="None" />
                @if ($editing === 'new')
                    <x-input label="Fund it goes to" name="g.fund_id" :options="$fundOptions" empty="Choose"
                             hint="All of it goes to this fund. To share it between funds, save and then choose Change the shares." />
                @endif
            </div>
            <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                <label class="flex items-center gap-2"><input type="checkbox" wire:model="g.requires_giver"> {{ __('A receipt for it must name the giver') }}</label>
                <label class="flex items-center gap-2"><input type="checkbox" wire:model="g.member_can_select"> {{ __('Members can choose it in the member app') }}</label>
                @if ($editing !== 'new')
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="g.is_active"> {{ __('In use') }}</label>
                @endif
            </div>
            <div class="flex gap-2">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="shut">{{ __('Close') }}</button>
            </div>
        </form>
    @endif

    {{-- ---------------------------------------------------------------- the shares of a giving --}}
    @if ($panel === 'shares' && $open)
        <form wire:submit="saveShares" class="card mb-4 space-y-4">
            <div>
                <h2 class="h2">{{ __('Shares of :name', ['name' => Labels::local($open->name, $open->name_local)]) }}</h2>
                <p class="hint">{{ __('Each receipt for this giving is divided between these funds. The shares must add up to 100%.') }}</p>
            </div>

            <div class="space-y-3">
                @foreach ($lines as $i => $line)
                    @php $class = $fundClass[$line['fund']] ?? null; @endphp
                    <div class="grid items-start gap-3 md:grid-cols-12" wire:key="line-{{ $i }}">
                        <x-input class="md:col-span-4" label="Fund" name="lines.{{ $i }}.fund" :options="$fundOptions" empty="Choose" live />
                        <x-input class="md:col-span-2" label="Share (%)" name="lines.{{ $i }}.percentage" inputmode="decimal" live />
                        @if ($class)
                            <x-input class="md:col-span-5" label="Account it is recorded on" name="lines.{{ $i }}.account" :options="$accountsOf($class)"
                                     empty="{{ ($usualAccount[$line['fund']] ?? null) ? __('Usual account of the fund (:account)', ['account' => $usualAccount[$line['fund']]]) : __('Choose') }}" />
                        @else
                            <div class="md:col-span-5"></div>
                        @endif
                        <div class="md:col-span-1 md:pt-7">
                            @if (count($lines) > 1)
                                <button type="button" class="text-xs text-red-700 underline" wire:click="removeLine({{ $i }})">{{ __('remove') }}</button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            @php $total = array_sum(array_map(fn ($l) => is_numeric($l['percentage']) ? (float) $l['percentage'] : 0, $lines)); @endphp
            <div class="flex flex-wrap items-center gap-4 text-sm">
                <button type="button" class="btn-light" wire:click="addLine">{{ __('Add another fund') }}</button>
                <span class="{{ abs($total - 100) < 0.00005 ? 'text-slate-600' : 'font-semibold text-red-700' }}">{{ __('Total: :total', ['total' => $percent($total)]) }}</span>
            </div>

            <div class="grid gap-4 border-t border-slate-200 pt-4 md:grid-cols-3">
                <x-input label="Starts on" name="from" type="date" min="{{ $earliest }}"
                         hint="{{ $earliest
                            ? __('Leave empty to start today. Receipts for this giving were issued up to :day, so the new shares cannot start before :first.', ['day' => Labels::day(\Illuminate\Support\Carbon::parse($earliest)->subDay()->toDateString()), 'first' => Labels::day($earliest)])
                            : __('Leave empty to start now. No receipt was issued for this giving yet, so the shares are simply replaced.') }}" />
                <p class="text-sm text-slate-600 md:col-span-2 md:pt-6">
                    {{ __('Receipts already issued are not changed: each keeps the shares that were in force on its day. The present shares end the day before the new ones start.') }}
                </p>
            </div>

            <div class="flex gap-2">
                <button type="submit" class="btn">{{ __('Save the shares') }}</button>
                <button type="button" class="btn-light" wire:click="shut">{{ __('Close') }}</button>
            </div>

            @if ($history->isNotEmpty())
                <div class="border-t border-slate-200 pt-4">
                    <h3 class="text-sm font-semibold">{{ __('Earlier shares') }}</h3>
                    <ul class="mt-2 space-y-1 text-sm text-slate-600">
                        @foreach ($history as $rows)
                            <li>{{ __(':from to :to', ['from' => $rows->first()->effective_from <= '2000-01-01' ? __('From the start') : Labels::day($rows->first()->effective_from), 'to' => Labels::day($rows->first()->effective_to)]) }}: {{ $sharesLine($rows) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </form>
    @endif

    {{-- ---------------------------------------------------------------- a fund --}}
    @if ($panel === 'fund')
        <form wire:submit="saveFund" class="card mb-4 space-y-4">
            <h2 class="h2">{{ $editing === 'new' ? __('Add a fund') : __('Change :name', ['name' => $f['name']]) }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Name" name="f.name" placeholder="Youth camp fund" />
                <x-input label="Name in the church's language" name="f.name_local" hint="Shown beside the name on receipts and messages. May be left empty." />
                @if ($editing === 'new')
                    <x-input label="Code" name="f.code" placeholder="YOUTH_CAMP" hint="A short word in capitals for reports. It cannot be changed later." />
                    <x-input label="Kind" name="f.fund_class" :options="Labels::FUND_CLASS" live
                             hint="Money held for the conference is remitted to it. The kind cannot be changed later." />
                @else
                    <div><span class="label">{{ __('Code') }}</span><p class="text-sm">{{ $f['code'] }}</p></div>
                    <div><span class="label">{{ __('Kind') }}</span><p class="text-sm">{{ Labels::of('FUND_CLASS', $f['fund_class']) }}</p></div>
                @endif
                <x-input label="Usual account" name="f.default_account_id" :options="$accountsOf($f['fund_class'])" empty="Choose"
                         hint="{{ $f['fund_class'] === 'conference' ? __('The account that shows what the church owes the conference for this fund.') : __('The income account its giving is recorded on.') }}" />
                <x-input label="Department (optional)" name="f.owner_group_id" :options="$groups" empty="None" />
                <x-input class="md:col-span-3" label="Description" name="f.description" />
            </div>
            @if ($editing !== 'new')
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="f.is_active"> {{ __('In use') }}</label>
            @endif
            <div class="flex gap-2">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="shut">{{ __('Close') }}</button>
            </div>
        </form>
    @endif

    {{-- ---------------------------------------------------------------- the lists --}}
    <div class="mb-2 mt-6 flex flex-wrap items-center justify-between gap-3">
        <h2 class="h2">{{ __('Kinds of giving and their shares') }}</h2>
@if ($canChange)         <button type="button" class="btn" wire:click="openGiving('new')">{{ __('Add a giving') }}</button> @endif
    </div>
    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Code') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Shared out to') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($givings as $giving)
                    @php $mine = $shares[$giving->id] ?? collect(); @endphp
                    <tr wire:key="g-{{ $giving->id }}" class="{{ $giving->is_active ? '' : 'text-slate-400' }}">
                        <td>
                            {{ Labels::local($giving->name, $giving->name_local) }}
                            @unless ($giving->is_active) <span class="badge">{{ __('Not in use') }}</span> @endunless
                            <div class="text-xs text-slate-500">
                                {{ implode(' · ', array_filter([$giving->department, $giving->requires_giver ? __('The giver is named') : null, $giving->member_can_select ? null : __('Not in the member app')])) }}
                            </div>
                        </td>
                        <td>{{ $giving->code }}</td>
                        <td>{{ Labels::of('GIVING_KIND', $giving->kind) }}</td>
                        <td>
                            @forelse ($mine as $start => $rows)
                                <div class="{{ $start > $today ? 'text-xs text-amber-800' : '' }}">
                                    @if ($start > $today) {{ __('From :day:', ['day' => Labels::day($start)]) }} @endif
                                    {{ $sharesLine($rows) }}
                                    @if ($start <= $today && $mine->count() > 1) <span class="text-xs text-slate-500">({{ __('until the change below') }})</span> @endif
                                </div>
                            @empty
                                <span class="text-red-700">{{ __('No shares: a receipt for it cannot be issued.') }}</span>
                            @endforelse
                        </td>
                        <td class="whitespace-nowrap text-right">
@if ($canChange)                             <button type="button" class="link" wire:click="openShares('{{ $giving->id }}')">{{ __('Change the shares') }}</button>
                            <button type="button" class="link ml-3" wire:click="openGiving('{{ $giving->id }}')">{{ __('Change') }}</button> @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mb-2 mt-8 flex flex-wrap items-center justify-between gap-3">
        <h2 class="h2">{{ __('Funds') }}</h2>
@if ($canChange)         <button type="button" class="btn" wire:click="openFund('new')">{{ __('Add a fund') }}</button> @endif
    </div>
    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Code') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Usual account') }}</th><th class="text-right">{{ __('Balance') }} ({{ $currency }})</th><th></th></tr></thead>
            <tbody>
                @foreach ($funds as $fund)
                    <tr wire:key="f-{{ $fund->id }}" class="{{ $fund->is_active ? '' : 'text-slate-400' }}">
                        <td>
                            {{ Labels::local($fund->name, $fund->name_local) }}
                            @unless ($fund->is_active) <span class="badge">{{ __('Not in use') }}</span> @endunless
                            @if ($fund->department) <div class="text-xs text-slate-500">{{ $fund->department }}</div> @endif
                        </td>
                        <td>{{ $fund->code }}</td>
                        <td>{{ Labels::of('FUND_CLASS', $fund->fund_class) }}</td>
                        <td>{{ $fund->account_code ? $fund->account_code.' '.Labels::local($fund->account_name, $fund->account_name_local) : '' }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($fund->balance) }}</td>
                        <td class="text-right">@if ($canChange) <button type="button" class="link" wire:click="openFund('{{ $fund->id }}')">{{ __('Change') }}</button> @endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
