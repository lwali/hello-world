@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">Money accounts</h1>
            <p class="hint">Each teller's drawer, the safe, the bank accounts and the mobile money tills.</p>
        </div>
        <button type="button" class="btn" wire:click="open('new')">Add a money account</button>
    </div>

    <x-notice :notice="$notice" />

    @unless ($status['cash_drawer_with_custodian'] && $status['safe'])
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
            Before the first receipt the church needs a safe and at least one cash drawer in a teller's name.
        </p>
    @endunless

    @if ($editing)
        <div class="card mb-4 space-y-5">
            <form wire:submit="save" class="space-y-4">
                <h2 class="h2">{{ $editing === 'new' ? 'Add a money account' : 'Change '.$name }}</h2>
                <div class="grid gap-4 md:grid-cols-3">
                    <x-input label="Name" name="name" placeholder="Teller 1, Main safe, NBC current, M-Pesa till" />
                    @if ($editing === 'new')
                        <x-input label="Kind" name="kind" :options="Labels::MONEY_ACCOUNT_KIND" live />
                    @else
                        <div><span class="label">Kind</span><p class="text-sm">{{ Labels::MONEY_ACCOUNT_KIND[$kind] }}</p></div>
                    @endif
                    <x-input label="{{ $kind === 'cash_drawer' ? 'Teller responsible' : 'Person responsible' }}" name="custodian" :options="$staff" empty="Nobody yet"
                             hint="{{ $kind === 'cash_drawer' ? 'A teller issues cash receipts into their own drawer' : '' }}" />
                    @if (in_array($kind, ['bank', 'mobile_money']))
                        <x-input label="{{ $kind === 'bank' ? 'Bank' : 'Mobile operator' }}" name="institution_name" />
                        @if ($kind === 'bank') <x-input label="Branch" name="branch" /> @endif
                        <x-input label="{{ $kind === 'bank' ? 'Account number' : 'Till or paybill number' }}" name="account_number" />
                    @endif
                    @if ($editing !== 'new')
                        <label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" wire:model="is_active"> In use</label>
                    @endif
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="btn">Save</button>
                    <button type="button" class="btn-light" wire:click="open('{{ $editing }}')">Close</button>
                </div>
            </form>

            @if ($editing !== 'new')
                <div class="border-t border-slate-200 pt-4">
                    <h3 class="text-sm font-semibold">Who else may use it</h3>
                    <p class="hint">The person responsible always may.</p>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($allowed as $user)
                            <li wire:key="al-{{ $user->id }}">
                                {{ $user->full_name }}
                                <span class="text-slate-500">{{ implode(' and ', array_filter([$user->can_receive ? 'receive into it' : null, $user->can_pay ? 'pay out of it' : null])) ?: 'see it only' }}</span>
                                <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="disallow('{{ $user->id }}')">remove</button>
                            </li>
                        @endforeach
                    </ul>
                    <form wire:submit="allow" class="mt-3 flex flex-wrap items-end gap-3">
                        <x-input label="User" name="userId" :options="$staff" empty="Choose" />
                        <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" wire:model="can_receive"> May receive into it</label>
                        <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" wire:model="can_pay"> May pay out of it</label>
                        <button type="submit" class="btn-light">Allow</button>
                    </form>
                </div>
            @endif
        </div>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>Name</th><th>Kind</th><th>Responsible</th><th>Bank or operator</th><th>Others who may use it</th><th class="text-right">Balance ({{ $currency }})</th><th></th></tr></thead>
            <tbody>
                @forelse ($accounts as $account)
                    <tr wire:key="m-{{ $account->id }}" class="{{ $account->is_active ? '' : 'text-slate-400' }}">
                        <td>{{ $account->name }} @unless ($account->is_active) <span class="badge">Not in use</span> @endunless</td>
                        <td>{{ Labels::MONEY_ACCOUNT_KIND[$account->kind] }}</td>
                        <td>{{ $account->custodian_name ?: ($account->kind === 'cash_drawer' ? 'Nobody yet' : '') }}</td>
                        <td>{{ implode(' ', array_filter([$account->institution_name, $account->branch, $account->account_number])) }}</td>
                        <td>{{ $account->allowed }}</td>
                        <td class="text-right tabular-nums">{{ number_format((float) $account->balance, 2) }}</td>
                        <td class="text-right"><button type="button" class="link" wire:click="open('{{ $account->id }}')">Change</button></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-slate-600">No money accounts yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
