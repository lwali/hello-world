@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">Pledges</h1>
            <p class="hint">What people promise towards a campaign. What they have given is summed from their receipts; choose the pledge on the receipt line.</p>
        </div>
        <div class="flex gap-2">
            @if ($canManage) <button type="button" class="btn-light" wire:click="edit('new')">Add a campaign</button> @endif
            <button type="button" class="btn" wire:click="startPledge">Record a pledge</button>
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($editing)
        <form wire:submit="saveCampaign" class="card mb-4 space-y-4">
            <h2 class="h2">{{ $editing === 'new' ? 'Add a campaign' : 'Change '.$c_name }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Name" name="c_name" placeholder="New roof 2027" />
                <x-input label="Giving it is receipted under" name="c_category" :options="$categories" empty="Choose" />
                <x-input label="Goal ({{ $currency }}, optional)" name="c_goal" inputmode="decimal" />
                <x-input label="Starts" name="c_start" type="date" />
                <x-input label="Ends (optional)" name="c_end" type="date" />
                <label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" wire:model="c_active"> Open for pledges</label>
            </div>
            <div class="flex gap-2">
                <button type="submit" class="btn">Save</button>
                <button type="button" class="btn-light" wire:click="edit('{{ $editing }}')">Close</button>
            </div>
        </form>
    @endif

    @if ($pledging)
        <form wire:submit="savePledge" class="card mb-4 space-y-4">
            <h2 class="h2">Record a pledge</h2>
            @if (! $openCampaigns)
                <p class="hint">There is no campaign open for pledges yet. @unless ($canManage) The Treasurer or the Assistant Treasurer adds campaigns. @endunless</p>
            @else
                <div class="grid gap-4 md:grid-cols-3">
                    <div>
                        @include('livewire.partials.person-picker', ['pickerLabel' => 'Who is pledging'])
                        @error('pickedId') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <x-input label="Campaign" name="p_campaign" :options="$openCampaigns" empty="Choose" />
                    <x-input label="Amount pledged ({{ $currency }})" name="p_amount" inputmode="decimal" />
                    <x-input label="Given" name="p_frequency" :options="Labels::PLEDGE_FREQUENCY" />
                    <x-input label="To be completed by (optional)" name="p_due" type="date" />
                    <x-input label="Note (optional)" name="p_notes" />
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="btn">Record the pledge</button>
                    <button type="button" class="btn-light" wire:click="startPledge">Close</button>
                </div>
            @endif
        </form>
    @endif

    <div class="card overflow-x-auto">
        <h2 class="h2">Campaigns</h2>
        <table class="tbl mt-2">
            <thead><tr><th>Campaign</th><th>Receipted under</th><th>Runs</th><th class="text-right">Goal ({{ $currency }})</th><th class="text-right">Pledged</th><th class="text-right">Given</th><th></th></tr></thead>
            <tbody>
                @forelse ($campaigns as $row)
                    <tr wire:key="c-{{ $row->id }}" class="{{ $row->is_active ? '' : 'text-slate-400' }}">
                        <td><button type="button" class="link" wire:click="$set('campaign', '{{ $campaign === $row->id ? '' : $row->id }}')">{{ $row->name }}</button>
                            @unless ($row->is_active) <span class="badge">Closed for pledges</span> @endunless
                            @if ($campaign === $row->id) <span class="badge-green">Shown below</span> @endif</td>
                        <td>{{ $row->category_name }}</td>
                        <td class="whitespace-nowrap">{{ date('j M Y', strtotime($row->start_date)) }}@if ($row->end_date) to {{ date('j M Y', strtotime($row->end_date)) }}@endif</td>
                        <td class="text-right tabular-nums">{{ $row->goal_amount === null ? '' : Labels::money($row->goal_amount) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($row->pledged) }} <span class="text-slate-500">({{ $row->pledges }})</span></td>
                        <td class="text-right tabular-nums">{{ Labels::money($row->paid) }}</td>
                        <td class="text-right">@if ($canManage) <button type="button" class="link" wire:click="edit('{{ $row->id }}')">Change</button> @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-slate-600">No campaign yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mt-4 overflow-x-auto">
        <h2 class="h2">Pledges @if ($campaign) <button type="button" class="link text-sm font-normal" wire:click="$set('campaign', '')">show every campaign</button> @endif</h2>
        <table class="tbl mt-2">
            <thead><tr><th>Who</th><th>Campaign</th><th class="text-right">Pledged ({{ $currency }})</th><th class="text-right">Given</th><th class="text-right">Still to give</th><th>State</th><th></th></tr></thead>
            <tbody>
                @forelse ($pledges as $pledge)
                    <tr wire:key="p-{{ $pledge->id }}" class="{{ $pledge->status === 'cancelled' ? 'text-slate-400' : '' }}">
                        <td>@if ($pledge->person_id) <a class="link" href="{{ route('people.show', $pledge->person_id) }}">{{ Labels::name($pledge) }}</a> <span class="text-slate-500">{{ $pledge->member_number }}</span>
                            @else {{ $pledge->household_name ?: $pledge->group_name }} @endif
                            @if ($pledge->notes) <div class="text-xs text-slate-500">{{ $pledge->notes }}</div> @endif</td>
                        <td>{{ $pledge->campaign_name }}
                            <div class="text-xs text-slate-500">{{ Labels::PLEDGE_FREQUENCY[$pledge->frequency] ?? $pledge->frequency }}@if ($pledge->due_date), by {{ date('j M Y', strtotime($pledge->due_date)) }}@endif</div></td>
                        <td class="text-right tabular-nums">{{ Labels::money($pledge->amount) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($pledge->paid) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money(max(0, (float) $pledge->outstanding)) }}</td>
                        <td><span class="{{ ['active' => 'badge-amber', 'fulfilled' => 'badge-green'][$pledge->status] ?? 'badge' }}">{{ Labels::PLEDGE_STATUS[$pledge->status] }}</span>
                            @if ($pledge->entered_via === 'member_app') <div class="text-xs text-slate-500">Made in the member app{{ $pledge->confirmed_at ? ', confirmed' : ', not confirmed yet' }}</div> @endif</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($pledge->status === 'active' && $pledge->entered_via === 'member_app' && ! $pledge->confirmed_at && $canConfirm)
                                <button type="button" class="link" wire:click="confirm('{{ $pledge->id }}')">Confirm</button>
                            @endif
                            @if ($pledge->status !== 'cancelled')
                                <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="withdraw('{{ $pledge->id }}')" wire:confirm="Withdraw this pledge?">withdraw</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-slate-600">No pledges recorded{{ $campaign ? ' for this campaign' : '' }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
