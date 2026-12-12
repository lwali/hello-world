@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('budgets.index') }}">{{ __('Budgets') }}</a></p>
        <h1 class="h1">{{ $budget->name }} <span class="font-normal text-slate-500">{{ $budget->fiscal_year }} · {{ __('version :version', ['version' => $budget->version]) }}</span></h1>
        <p class="mt-1 flex flex-wrap items-center gap-2 text-sm">
            <span class="{{ ['draft' => 'badge-amber', 'approved' => 'badge-green'][$budget->status] ?? 'badge' }}" data-test="status">{{ Labels::of('BUDGET_STATUS', $budget->status) }}</span>
            @if ($budget->created_by_name) <span>{{ __('Entered by :name on :when.', ['name' => $budget->created_by_name, 'when' => Labels::time($budget->created_at, $tz)]) }}</span> @endif
            @if ($budget->approved_at) <span>{{ __('Approved by :name on :when.', ['name' => $budget->approved_by_name, 'when' => Labels::time($budget->approved_at, $tz)]) }}</span> @endif
        </p>
        @if ($budget->board_vote_date || $budget->business_vote_date)
            <p class="hint mt-1">
                @if ($budget->board_vote_date) {{ __('Voted by the church board on :date.', ['date' => Labels::date($budget->board_vote_date)]) }} @endif
                @if ($budget->business_vote_date) {{ __('Voted by the business meeting on :date.', ['date' => Labels::date($budget->business_vote_date)]) }} @endif
            </p>
        @endif
        @if (! $draft && $budget->notes) <p class="hint mt-1">{{ $budget->notes }}</p> @endif
        @if ($budget->status === 'superseded') <p class="hint mt-1">{{ __('A later version has taken this one\'s place.') }}</p> @endif
    </div>

    <x-notice :notice="$notice" />

    @if ($editing)
        <form wire:submit="save" class="card mb-4">
            <h2 class="h2 mb-2">{{ __('The lines of the budget') }}</h2>
            <div class="mb-3 grid gap-3 sm:grid-cols-3">
                <x-input label="Name" name="name" />
                <x-input label="Note (optional)" name="notes" class="sm:col-span-2" />
            </div>
            <div class="overflow-x-auto">
                <table class="tbl">
                    <thead>
                        <tr><th>{{ __('Account') }}</th><th>{{ __('Fund') }}</th><th>{{ __('Department (optional)') }}</th>
                            <th class="text-right">{{ __('Amount for the year') }} ({{ $currency }})</th><th>{{ __('Note') }}</th><th></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $i => $line)
                            <tr wire:key="line-{{ $i }}">
                                <td class="min-w-56">
                                    <select class="field-sm" wire:model="lines.{{ $i }}.accountId" aria-label="{{ __('Account') }}">
                                        <option value="">{{ __('Choose') }}</option>
                                        @foreach ($accounts as $group => $options)
                                            <optgroup label="{{ $group }}">
                                                @foreach ($options as $id => $text) <option value="{{ $id }}">{{ $text }}</option> @endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                    @error("lines.$i.accountId") <p class="error" role="alert">{{ $message }}</p> @enderror
                                </td>
                                <td class="min-w-44">
                                    <select class="field-sm" wire:model="lines.{{ $i }}.fundId" aria-label="{{ __('Fund') }}">
                                        <option value="">{{ __('Choose') }}</option>
                                        @foreach ($funds as $id => $text) <option value="{{ $id }}">{{ $text }}</option> @endforeach
                                    </select>
                                    @error("lines.$i.fundId") <p class="error" role="alert">{{ $message }}</p> @enderror
                                </td>
                                <td class="min-w-40">
                                    <select class="field-sm" wire:model="lines.{{ $i }}.groupId" aria-label="{{ __('Department') }}">
                                        <option value="">{{ __('The whole church') }}</option>
                                        @foreach ($groups as $id => $text) <option value="{{ $id }}">{{ $text }}</option> @endforeach
                                    </select>
                                </td>
                                <td>
                                    @if ($line['byMonth'])
                                        <p class="w-36 py-1.5 text-right font-medium tabular-nums" data-test="year-{{ $i }}">{{ Labels::money(array_sum(array_map(fn ($m) => (float) str_replace([',', ' '], '', (string) $m), $line['months']))) }}</p>
                                    @else
                                        <input type="text" inputmode="decimal" class="field-sm w-36 text-right" wire:model.blur="lines.{{ $i }}.amount" aria-label="{{ __('Amount for the year') }}">
                                    @endif
                                    @error("lines.$i.amount") <p class="error" role="alert">{{ $message }}</p> @enderror
                                    <button type="button" class="link text-xs" wire:click="byMonth({{ $i }})">{{ $line['byMonth'] ? __('One amount for the year') : __('Month by month') }}</button>
                                </td>
                                <td><input type="text" class="field-sm min-w-32" wire:model="lines.{{ $i }}.notes" aria-label="{{ __('Note') }}"></td>
                                <td><button type="button" class="link" wire:click="removeLine({{ $i }})">{{ __('Remove') }}</button></td>
                            </tr>
                            @if ($line['byMonth'])
                                <tr wire:key="months-{{ $i }}" class="bg-slate-50" data-test="months-{{ $i }}">
                                    <td colspan="6">
                                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-6 xl:grid-cols-12">
                                            @foreach ($monthNames as $m => $monthName)
                                                <label class="block text-xs text-slate-600">{{ $monthName }}
                                                    <input type="text" inputmode="decimal" class="field-sm text-right" wire:model.blur="lines.{{ $i }}.months.{{ $m }}">
                                                    @error("lines.$i.months.$m") <span class="error" role="alert">{{ $message }}</span> @enderror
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
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" class="btn-light" wire:click="addLine">{{ __('Add a line') }}</button>
                <button type="submit" class="btn">{{ __('Save the draft') }}</button>
                <button type="button" class="btn-danger" wire:click="delete" wire:confirm="{{ __('Delete this draft? Its lines are deleted with it.') }}">{{ __('Delete the draft') }}</button>
            </div>
            <p class="hint mt-2">{{ __('A budget is for the church\'s own funds; tithe and conference offerings have their goals under Conference goals. A line with no department counts everything on its account and fund.') }}
                {{ __('A line is one amount for the year, split into equal monthly portions, unless you type it month by month.') }}
                {{ __('Save before someone else approves it: they approve what is saved.') }}</p>
        </form>
    @endif

    @if ($canApprove)
        <form wire:submit="approve" class="card mb-4 space-y-3">
            <h2 class="h2">{{ __('Approve this budget') }}</h2>
            <p class="hint">{{ __('Once approved it is in force and cannot be changed. If an earlier version was in force, this one takes its place.') }}</p>
            <div class="grid gap-3 sm:grid-cols-3">
                <x-input label="Voted by the church board on (optional)" name="boardVoteDate" type="date" />
                <x-input label="Voted by the business meeting on (optional)" name="businessVoteDate" type="date" />
                <x-input label="Note (optional)" name="approvalNote" />
            </div>
            <button type="submit" class="btn" wire:confirm="{{ __('Approve this budget as it stands?') }}">{{ __('Approve the budget') }}</button>
        </form>
    @elseif ($ownDraft)
        <p class="card mb-4 text-sm" data-test="own-draft">{{ __('You entered this budget yourself; someone else approves it.') }}</p>
    @endif

    @if (! $draft && $canManage && $budget->is_latest && ! $hasDraft && $budget->fiscal_year_status !== 'closed')
        <div class="card mb-4 flex flex-wrap items-center gap-3">
            <p class="text-sm">{{ __('To change this budget, enter a new version. It starts with the same lines, and this one stays in force until the new one is approved.') }}</p>
            <button type="button" class="btn-light" wire:click="newVersion">{{ __('Enter a new version') }}</button>
        </div>
    @endif

    @if ($budget->lines > 0)
        <div class="card mb-4 flex flex-wrap items-end gap-3">
            <div>
                <h2 class="h2">{{ __('Budget against actual') }}</h2>
                <p class="hint">{{ __('What the budget plans beside what was really earned and spent, by the actual date.') }}</p>
            </div>
            <x-input label="Up to" name="asOf" type="date" live />
            <a class="btn" href="{{ route('budgets.download', ['budget' => $budget->id, 'format' => 'xlsx', 'asOf' => $asOf]) }}" data-test="excel">{{ __('Download Excel') }}</a>
            <a class="btn-light" href="{{ route('budgets.download', ['budget' => $budget->id, 'format' => 'pdf', 'asOf' => $asOf]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
        </div>
        @include('livewire.reports.partials.tables', ['document' => $document])
    @endif
</div>
