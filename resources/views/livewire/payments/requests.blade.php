@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Expense requests') }}</h1>
        <p class="hint">{{ __('A department says what money it needs and from which fund, and a second person approves or refuses it. Nobody decides their own request. An approved request is paid with a payment voucher.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($canAsk)
        <form wire:submit="ask" class="card mb-4">
            <h2 class="h2">{{ __('Ask for an expense') }}</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="f-fundId" class="label">{{ __('Fund that pays') }}</label>
                    <select id="f-fundId" class="field-sm" wire:model="fundId">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($funds as $fund)
                            <option value="{{ $fund->id }}">{{ Labels::local($fund->name, $fund->name_local) }} ({{ __('holds :amount', ['amount' => Labels::money($fund->balance)]) }})</option>
                        @endforeach
                    </select>
                    @error('fundId') <p class="error" role="alert">{{ $message }}</p> @enderror
                </div>
                <x-input label="Department" name="groupId" :options="$groups" empty="None" />
                <x-input label="To be paid to" name="payeeId" :options="$payees" empty="Not known yet" />
                <x-input label="Needed by" name="neededBy" type="date" />
                <x-input label="What the money is for" name="description" class="sm:col-span-2 lg:col-span-4" />
            </div>

            <table class="tbl mt-3">
                <tbody>
                    @foreach ($lines as $i => $line)
                        <tr wire:key="nl-{{ $i }}">
                            <td><x-input label="Kind of expense" name="lines.{{ $i }}.categoryId" :options="$categories" empty="Choose" /></td>
                            <td><x-input label="Details" name="lines.{{ $i }}.description" /></td>
                            <td><x-input label="Amount" name="lines.{{ $i }}.amount" inputmode="decimal" /></td>
                            <td class="text-right align-bottom">
                                @if (count($lines) > 1)
                                    <button type="button" class="text-xs text-red-700 underline" wire:click="removeLine({{ $i }})">{{ __('remove') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="mt-3 flex flex-wrap gap-3">
                <button type="button" class="btn-light" wire:click="addLine">{{ __('Add a line') }}</button>
                <button type="submit" class="btn">{{ __('Send the request') }}</button>
            </div>
            @if (! $categories)
                <p class="error" role="alert">{{ __('There is no expense category yet. The Treasurer or the Administrator adds them under Payees and expense categories.') }}</p>
            @endif
        </form>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for approval') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Request') }}</th><th>{{ __('What for') }}</th><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Asked by') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($waiting as $r)
                    <tr wire:key="w-{{ $r->request_id }}">
                        <td class="whitespace-nowrap">{{ $r->request_number }}<div class="text-xs text-slate-500">{{ Labels::date($r->request_date) }}</div></td>
                        <td>@include('livewire.payments.partials.request-what', ['r' => $r])</td>
                        <td>{{ Labels::local($r->fund_name, $r->fund_name_local) }}
                            <div class="text-xs {{ $r->fund_holds < $r->total_amount ? 'text-red-700' : 'text-slate-500' }}">{{ __('holds :amount', ['amount' => Labels::money($r->fund_holds)]) }}</div></td>
                        <td class="text-right tabular-nums">{{ Labels::money($r->total_amount) }}</td>
                        <td>{{ $r->requested_by_name }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($r->requested_by === $me)
                                <button type="button" class="text-xs text-red-700 underline" wire:click="cancel('{{ $r->request_id }}')" wire:confirm="{{ __('Withdraw this request? Nothing will be paid.') }}">{{ __('withdraw') }}</button>
                            @elseif ($canApprove)
                                <button type="button" class="btn" wire:click="show('approve', '{{ $r->request_id }}')">{{ __('Approve') }}</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $r->request_id }}')">{{ __('Refuse') }}</button>
                            @else
                                <span class="text-slate-500">{{ __('Someone else approves it') }}</span>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'approve:'.$r->request_id)
                        <tr wire:key="wa-{{ $r->request_id }}" class="bg-slate-50"><td colspan="6">
                            <form wire:submit="approve('{{ $r->request_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Note, such as the board minute" name="reason" class="min-w-72 flex-1" />
                                <x-input label="Date of the board vote, if any" name="boardVoteDate" type="date" />
                                <button type="submit" class="btn">{{ __('Approve the request') }}</button>
                                <button type="button" class="btn-light" wire:click="show('approve', '{{ $r->request_id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @elseif ($open === 'refuse:'.$r->request_id)
                        <tr wire:key="wr-{{ $r->request_id }}" class="bg-slate-50"><td colspan="6">
                            <form wire:submit="refuse('{{ $r->request_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why it is refused" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ __('Refuse the request') }}</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $r->request_id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="6" class="text-slate-600">{{ __('No request is waiting.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Approved, to be paid') }}</h2>
        @if ($canPay && $approved->isNotEmpty())
            <p class="hint"><a class="link" href="{{ route('payments.index') }}">{{ __('Pay them under Payment vouchers') }}</a></p>
        @endif
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Request') }}</th><th>{{ __('What for') }}</th><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th class="text-right">{{ __('Paid') }}</th><th class="text-right">{{ __('Left to pay') }}</th><th>{{ __('Approved by') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($approved as $r)
                    <tr wire:key="a-{{ $r->request_id }}">
                        <td class="whitespace-nowrap">{{ $r->request_number }}<div class="text-xs text-slate-500">{{ Labels::date($r->request_date) }}</div></td>
                        <td>@include('livewire.payments.partials.request-what', ['r' => $r])</td>
                        <td>{{ Labels::local($r->fund_name, $r->fund_name_local) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($r->total_amount) }}</td>
                        <td class="text-right tabular-nums">{{ $r->paid > 0 ? Labels::money($r->paid) : '' }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($r->left_to_pay) }}</td>
                        <td>{{ $r->decided_by_name }}<div class="text-xs text-slate-500">{{ Labels::time($r->decided_at, $tz) }}@if ($r->decision_note). {{ $r->decision_note }}@endif</div></td>
                        <td class="whitespace-nowrap text-right">
                            @if ($r->paid == 0 && ($r->requested_by === $me || $canApprove))
                                <button type="button" class="link" wire:click="show('cancel', '{{ $r->request_id }}')">{{ __('Cancel') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'cancel:'.$r->request_id)
                        <tr wire:key="ac-{{ $r->request_id }}" class="bg-slate-50"><td colspan="8">
                            <form wire:submit="cancel('{{ $r->request_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why it is no longer needed" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ __('Cancel the request') }}</button>
                                <button type="button" class="btn-light" wire:click="show('cancel', '{{ $r->request_id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="text-slate-600">{{ __('No approved request is waiting to be paid.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __('Finished in the last 90 days') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Request') }}</th><th>{{ __('What for') }}</th><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('State') }}</th></tr></thead>
            <tbody>
                @forelse ($recent as $r)
                    <tr wire:key="d-{{ $r->request_id }}">
                        <td class="whitespace-nowrap">{{ $r->request_number }}<div class="text-xs text-slate-500">{{ Labels::date($r->request_date) }}</div></td>
                        <td>@include('livewire.payments.partials.request-what', ['r' => $r])</td>
                        <td>{{ Labels::local($r->fund_name, $r->fund_name_local) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($r->total_amount) }}</td>
                        <td><span class="{{ $r->status === 'paid' ? 'badge-green' : ($r->status === 'rejected' ? 'badge-red' : 'badge') }}">{{ Labels::of('REQUEST_STATUS', $r->status) }}</span>
                            <div class="text-xs text-slate-500">
                                {{ __('Asked by :name.', ['name' => $r->requested_by_name]) }}
                                @if ($r->status === 'paid') {{ __('Approved by :name, :time.', ['name' => $r->decided_by_name, 'time' => Labels::time($r->decided_at, $tz)]) }} @endif
                                @if ($r->status === 'rejected') {{ __('Refused by :name: :reason', ['name' => $r->decided_by_name, 'reason' => $r->decision_note]) }} @endif
                                @if ($r->status === 'cancelled' && $r->decision_note) {{ $r->decision_note }} @endif
                            </div></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No request was finished in the last 90 days.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
