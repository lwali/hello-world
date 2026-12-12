@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('budgets.index') }}">{{ __('Budgets') }}</a></p>
        <h1 class="h1">{{ __('Conference goals') }}</h1>
        <p class="hint">{{ __('The goals the conference gives the church for tithe and for offerings, and what has been collected against them.') }}
            {{ __('This money is received for the conference and sent on to it, so it is kept beside the church\'s budget and not in it.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        <x-input label="Fiscal year" name="year" :options="$years" live />
        <x-input label="Up to" name="asOf" type="date" live />
        <a class="btn" href="{{ route('budgets.goals.download', ['format' => 'xlsx', 'year' => $year, 'asOf' => $asOf]) }}" data-test="excel">{{ __('Download Excel') }}</a>
        <a class="btn-light" href="{{ route('budgets.goals.download', ['format' => 'pdf', 'year' => $year, 'asOf' => $asOf]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
    </div>

    @if ($canManage)
        <form wire:submit="save" class="card mb-4">
            <h2 class="h2 mb-2">{{ __('The goals for :year', ['year' => $figures['fiscal_year']]) }}</h2>
            <div class="overflow-x-auto">
                <table class="tbl">
                    <thead>
                        <tr><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Goal for the year') }} ({{ $currency }})</th><th>{{ __('Note') }}</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($goals as $fundId => $goal)
                            @php $fund = $funds[$fundId] ?? null; @endphp
                            @continue($fund === null)
                            <tr wire:key="goal-{{ $fundId }}">
                                <td class="min-w-56">{{ Labels::local($fund['name'], $fund['name_local']) }}
                                    @if ($fund['set_by_name']) <div class="text-xs text-slate-500">{{ __('Set by :name on :when.', ['name' => $fund['set_by_name'], 'when' => Labels::time($fund['set_at'], $tz)]) }}</div> @endif</td>
                                <td class="text-right">
                                    @if ($goal['byMonth'])
                                        <p class="py-1.5 font-medium tabular-nums" data-test="year-{{ $fund['code'] }}">{{ Labels::money(array_sum(array_map(fn ($m) => (float) str_replace([',', ' '], '', (string) $m), $goal['months']))) }}</p>
                                    @else
                                        <input type="text" inputmode="decimal" class="field-sm ml-auto w-40 text-right" wire:model.blur="goals.{{ $fundId }}.amount"
                                               aria-label="{{ __('Goal for the year') }}" data-test="goal-{{ $fund['code'] }}">
                                    @endif
                                    @error("goals.$fundId.amount") <p class="error" role="alert">{{ $message }}</p> @enderror
                                    <button type="button" class="link text-xs" wire:click="byMonth('{{ $fundId }}')">{{ $goal['byMonth'] ? __('One amount for the year') : __('Month by month') }}</button>
                                </td>
                                <td><input type="text" class="field-sm min-w-40" wire:model="goals.{{ $fundId }}.notes" aria-label="{{ __('Note') }}"></td>
                            </tr>
                            @if ($goal['byMonth'])
                                <tr wire:key="goal-months-{{ $fundId }}" class="bg-slate-50" data-test="months-{{ $fund['code'] }}">
                                    <td colspan="3">
                                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-6 xl:grid-cols-12">
                                            @foreach ($monthNames as $m => $monthName)
                                                <label class="block text-xs text-slate-600">{{ $monthName }}
                                                    <input type="text" inputmode="decimal" class="field-sm text-right" wire:model.blur="goals.{{ $fundId }}.months.{{ $m }}">
                                                    @error("goals.$fundId.months.$m") <span class="error" role="alert">{{ $message }}</span> @enderror
                                                </label>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3"><button type="submit" class="btn">{{ __('Save the goals') }}</button></div>
            <p class="hint mt-2">{{ __('A goal is one amount for the year, split into equal monthly portions, unless you type it month by month. Leave a fund empty if the conference gave no goal for it.') }}</p>
        </form>
    @endif

    <p class="mb-2 text-sm font-medium" data-test="period">{{ $document->period }}</p>
    @include('livewire.reports.partials.tables', ['document' => $document])
</div>
