@use('App\Support\Labels')
@use('Illuminate\Support\Carbon')
<div>
    <p class="text-sm"><a class="link" href="{{ route('platform.churches') }}">Churches and subscriptions</a></p>
    <h1 class="h1 mb-4">{{ $f['name'] }} @unless ($is_active) <span class="badge">Closed</span> @endunless</h1>
    <x-notice :notice="$notice" />

    @if ($link)
        <div class="card mb-4 border border-teal-200" data-test="invite-link">
            <p class="text-sm">
                Pass this link to <strong>{{ $link['name'] }}</strong> (username <strong>{{ $link['username'] }}</strong>). With it they set their own password. It works once, {{ $link['life'] }}.
                @if ($link['emailed']) It was also sent to {{ $link['email'] }}. @endif
            </p>
            <input type="text" readonly class="field-sm mt-2 font-mono" value="{{ $link['link'] }}" aria-label="The link" onfocus="this.select()">
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            {{-- setup --}}
            <section class="card" data-test="setup">
                <h2 class="h2 mb-2">Setup</h2>
                <div class="grid gap-4 md:grid-cols-2">
                    <ul class="space-y-1 text-sm">
                        @foreach (Labels::SETUP_ITEM as $key => $label)
                            <li class="flex items-start gap-2">
                                <span class="{{ $status[$key] ? 'text-teal-700' : 'text-red-700' }}" aria-hidden="true">{{ $status[$key] ? '✓' : '✗' }}</span>
                                <span>{{ $label }} <span class="sr-only">{{ $status[$key] ? '(in place)' : '(missing)' }}</span></span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="text-sm">
                        <p class="font-medium {{ $status['ready_for_first_receipt'] ? 'text-teal-800' : 'text-red-700' }}">
                            {{ $status['ready_for_first_receipt'] ? 'Ready: the church can issue its first receipt.' : 'Not ready for its first receipt yet.' }}
                        </p>
                        <p class="mt-2 text-slate-600">{{ $status['money_accounts'] }} money accounts{{ $status['bank_or_mobile_money_account'] ? '' : ', none of them a bank or mobile money account' }}.
                            SMS service: {{ $status['sms_subscription'] ? 'yes' : 'no' }}.</p>
                        <h3 class="mt-3 font-semibold">Administrators</h3>
                        <ul class="mt-1 space-y-1">
                            @forelse ($administrators as $administrator)
                                <li wire:key="adm-{{ $administrator->user_id }}">
                                    {{ $administrator->full_name }} <span class="text-slate-500">({{ $administrator->username }})</span>
                                    @if (! $administrator->is_active) <span class="badge">Inactive</span>
                                    @elseif (! $administrator->has_password) <span class="badge-amber">Has not set a password</span>
                                    @elseif (! $administrator->last_login_at) <span class="badge-amber">Has not signed in</span> @endif
                                    <button type="button" class="link ml-1" wire:click="sendLink('{{ $administrator->user_id }}')">{{ $administrator->has_password ? 'Password link' : 'Invite again' }}</button>
                                </li>
                            @empty
                                <li class="text-red-700">None yet.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>

                <form wire:submit="setUp" class="mt-5 space-y-4 border-t border-slate-200 pt-4">
                    <h3 class="text-sm font-semibold">{{ $status['ready_for_first_receipt'] ? 'Add an Administrator or a money account' : 'Set the church up' }}</h3>
                    <p class="hint">This gives the church its roles, chart of accounts, funds and giving categories, its first fiscal year, a safe and a first teller's drawer, and its first Administrator. What is already in place is left alone. The Administrator records no money: they invite the Treasurer and the tellers and name a teller for the drawer, and then the church is ready for its first receipt.</p>
                    <div class="grid gap-4 md:grid-cols-4">
                        <x-input label="Administrator's username" name="adminUsername" hint="An existing login, or a new one" autocomplete="off" />
                        <x-input label="Full name" name="adminName" hint="For a new login" />
                        <x-input label="Email" name="adminEmail" type="email" />
                        <x-input label="Phone" name="adminPhone" type="tel" />
                        <x-input label="First fiscal year starts" name="fiscalYearStart" type="date" hint="Used only if the church has no fiscal year" />
                    </div>
                    <div class="grid gap-4 md:grid-cols-3">
                        <x-input label="Bank account (optional)" name="bankName" placeholder="NBC current" />
                        <x-input label="Bank" name="bankInstitution" placeholder="NBC" />
                        <x-input label="Account number" name="bankNumber" />
                        <x-input label="Mobile money till (optional)" name="mobileName" placeholder="M-Pesa till" />
                        <x-input label="Operator" name="mobileOperator" placeholder="Vodacom" />
                        <x-input label="Till or paybill number" name="mobileNumber" />
                    </div>
                    <button type="submit" class="btn" wire:loading.attr="disabled">{{ $status['ready_for_first_receipt'] ? 'Add' : 'Set up' }}</button>
                </form>
            </section>

            {{-- subscriptions --}}
            <section class="card">
                <h2 class="h2 mb-2">Subscriptions</h2>
                <div class="overflow-x-auto">
                    <table class="tbl min-w-[40rem]">
                        <thead><tr><th>Service</th><th>Package</th><th>State</th><th>From</th><th>Until</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($subscriptions as $subscription)
                                @php
                                    $open = ! in_array($subscription->status, ['cancelled', 'expired']);
                                @endphp
                                <tr wire:key="s-{{ $subscription->id }}" class="{{ $open ? '' : 'text-slate-400' }}">
                                    <td>{{ $subscription->service_name }}</td>
                                    <td>{{ $subscription->plan_name }} @if ($subscription->price > 0) · {{ trim($subscription->currency_code) }} {{ number_format((float) $subscription->price) }} @endif</td>
                                    <td><span class="{{ $subscription->in_service_today ? 'badge-green' : ($open ? 'badge-red' : 'badge') }}">{{ Labels::SUBSCRIPTION_STATUS[$subscription->effective_status] ?? $subscription->effective_status }}</span>
                                        @if ($subscription->status_reason && in_array($subscription->status, ['suspended', 'past_due', 'cancelled'])) <span class="text-slate-500">{{ $subscription->status_reason }}</span> @endif</td>
                                    <td class="whitespace-nowrap">{{ Carbon::parse($subscription->starts_on)->format('j M Y') }}</td>
                                    <td class="whitespace-nowrap">{{ $subscription->ends_on ? Carbon::parse($subscription->ends_on)->format('j M Y') : 'No end' }}
                                        @if ($subscription->days_left !== null) <span class="text-slate-500">({{ $subscription->days_left }} days)</span> @endif</td>
                                    <td class="whitespace-nowrap text-right">
                                        @if ($subscription->status !== 'cancelled')
                                            <button type="button" class="link" wire:click="openSub('{{ $subscription->id }}', 'renew')">Renew</button>
                                        @endif
                                        @if ($open)
                                            @if ($subscription->status === 'suspended')
                                                <button type="button" class="link ml-2" wire:click="resume('{{ $subscription->id }}')">Resume</button>
                                            @else
                                                <button type="button" class="link ml-2" wire:click="openSub('{{ $subscription->id }}', 'suspended')">Suspend</button>
                                            @endif
                                            <button type="button" class="ml-2 text-red-700 underline" wire:click="openSub('{{ $subscription->id }}', 'cancelled')">Cancel</button>
                                        @endif
                                    </td>
                                </tr>
                                @if ($subId === $subscription->id)
                                    <tr wire:key="sf-{{ $subscription->id }}">
                                        <td colspan="6" class="bg-slate-50">
                                            @if ($subAction === 'renew')
                                                <form wire:submit="renew" class="flex flex-wrap items-end gap-3">
                                                    <x-input label="New end date" name="renewTo" type="date" />
                                                    <x-input label="Note (payment reference)" name="reason" />
                                                    <button type="submit" class="btn">Renew</button>
                                                </form>
                                            @else
                                                <form wire:submit="setStatus('{{ $subAction }}')" class="flex flex-wrap items-end gap-3">
                                                    <x-input label="Reason" name="reason" />
                                                    <button type="submit" class="btn-danger">{{ $subAction === 'cancelled' ? 'Cancel the subscription (final)' : 'Suspend' }}</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr><td colspan="6" class="text-red-700">No subscription.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <form wire:submit="subscribe" class="mt-4 space-y-3 border-t border-slate-200 pt-4">
                    <h3 class="text-sm font-semibold">Subscribe to a service</h3>
                    <div class="grid gap-3 md:grid-cols-3">
                        <x-input label="Service" name="service" :options="$services" live />
                        <x-input label="Package" name="plan" :options="$plans" empty="None (terms by hand)" />
                        <x-input label="Starts as" name="subStatus" :options="['active' => 'Active', 'trial' => 'Trial']" />
                        <x-input label="From" name="startsOn" type="date" hint="Empty means today" />
                        <x-input label="Until" name="endsOn" type="date" hint="Empty uses the package's length" />
                        <x-input label="Note" name="subNotes" />
                    </div>
                    <button type="submit" class="btn">Subscribe</button>
                </form>
            </section>

            {{-- details --}}
            <form wire:submit="saveDetails" class="card space-y-4">
                <h2 class="h2">Details</h2>
                <div class="grid gap-4 md:grid-cols-3">
                    <x-input label="Name" name="f.name" />
                    <x-input label="Code" name="f.code" />
                    <x-input label="Kind" name="f.church_type" :options="Labels::CHURCH_TYPE" />
                    <x-input label="Conference" name="f.conference_id" :options="$conferences" empty="Not set" />
                    <x-input label="Language" name="f.default_language" :options="Labels::LANGUAGE" />
                    <x-input label="Phone" name="f.phone" type="tel" />
                    <x-input label="Email" name="f.email" type="email" />
                    <x-input label="City or town" name="f.city" />
                    <x-input label="Region" name="f.region" />
                    <x-input label="Country" name="f.country_code" maxlength="2" />
                    <x-input label="Currency" name="f.currency_code" maxlength="3" />
                    <x-input label="Time zone" name="f.timezone" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_active"> The church is active (its users can sign in to it)</label>
                <button type="submit" class="btn">Save</button>
            </form>
        </div>

        <div class="space-y-4">
            <section class="card">
                <h2 class="h2 mb-2">SMS credit</h2>
                <p class="text-sm"><strong class="text-lg">{{ number_format($credit?->balance ?? 0) }}</strong> left ·
                    {{ number_format($credit?->used_this_month ?? 0) }} used this month
                    @if ($credit?->is_low) <span class="badge-amber">Low</span> @endif</p>
                <form wire:submit="addCredit" class="mt-3 space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <x-input label="SMS units" name="units" type="number" />
                        <x-input label="As" name="creditType" :options="['top_up' => 'Top-up', 'refund' => 'Refund', 'adjustment' => 'Correction (+ or -)']" />
                    </div>
                    <x-input label="Invoice or payment reference" name="reference" />
                    <x-input label="Note" name="creditNote" hint="Needed for a correction" />
                    <button type="submit" class="btn">Add credit</button>
                </form>
                @if ($creditEntries->isNotEmpty())
                    <ul class="mt-4 space-y-1 border-t border-slate-200 pt-3 text-sm text-slate-600">
                        @foreach ($creditEntries as $entry)
                            <li>{{ Carbon::parse($entry->created_at)->format('j M Y') }}: {{ $entry->units > 0 ? '+' : '' }}{{ number_format($entry->units) }}
                                {{ str_replace('_', ' ', $entry->entry_type) }} {{ $entry->reference }} {{ $entry->note }}</li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="card">
                <h2 class="h2 mb-2">SMS sender ID</h2>
                @if ($sender)
                    <p class="text-sm"><strong>{{ $sender->sender_id }}</strong>
                        <span class="{{ ['approved' => 'badge-green', 'rejected' => 'badge-red'][$sender->status] ?? 'badge-amber' }}">{{ ['pending' => 'Waiting for an answer', 'approved' => 'Approved', 'rejected' => 'Rejected'][$sender->status] }}</span>
                        @if ($sender->provider) <span class="text-slate-500">registered with {{ $sender->provider }}</span> @endif</p>
                    @if ($sender->review_note) <p class="hint">{{ $sender->review_note }}</p> @endif
                    <div class="mt-3 space-y-3">
                        <x-input label="Registered with (SMS provider)" name="provider" />
                        <x-input label="Note to the church" name="reviewNote" />
                        <div class="flex gap-2">
                            <button type="button" class="btn" wire:click="reviewSenderId(true)">Approve</button>
                            <button type="button" class="btn-danger" wire:click="reviewSenderId(false)">Reject</button>
                        </div>
                    </div>
                @else
                    <p class="text-sm text-slate-600">The church has not asked for its own sender ID. Its SMS go out under the platform's name.</p>
                @endif
            </section>
        </div>
    </div>
</div>
