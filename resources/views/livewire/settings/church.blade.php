@use('App\Support\Labels')
@use('Illuminate\Support\Carbon')
<div>
    <h1 class="h1 mb-4">Church settings</h1>
    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <form wire:submit="saveDetails" class="card space-y-4">
                <h2 class="h2">The church</h2>
                <div class="grid gap-4 md:grid-cols-2">
                    <x-input label="Name" name="f.name" hint="As it appears on receipts and messages" />
                    <x-input label="Language of receipts and messages" name="default_language" :options="Labels::LANGUAGE" />
                    <x-input label="Phone" name="f.phone" type="tel" />
                    <x-input label="Email" name="f.email" type="email" />
                    <x-input label="Address" name="f.address_line1" />
                    <x-input label="Address, second line" name="f.address_line2" />
                    <x-input label="City or town" name="f.city" />
                    <x-input label="Region" name="f.region" />
                </div>
                <p class="hint">
                    Code {{ $church->code }} · {{ $church->conference ?: 'no conference set' }} · currency {{ $church->currency_code }} · time zone {{ $church->timezone }}.
                    These are changed by the platform admin.
                </p>
                <button type="submit" class="btn">Save</button>
            </form>

            <form wire:submit="saveSettings" class="card space-y-4">
                <h2 class="h2">Receipt messages</h2>
                <fieldset class="space-y-1 text-sm">
                    <legend class="label">When a giver's message goes out</legend>
                    <label class="flex items-start gap-2"><input type="radio" class="mt-1" wire:model="send_mode" value="teller_close">
                        <span>When the teller closes the day. A receipt voided before then sends nothing.</span></label>
                    <label class="flex items-start gap-2"><input type="radio" class="mt-1" wire:model="send_mode" value="immediate">
                        <span>As soon as the receipt is issued.</span></label>
                </fieldset>
                <div class="grid gap-4 md:grid-cols-2">
                    <x-input label="Send waiting messages by themselves after this many hours" name="auto_release_hours" type="number" min="0"
                             hint="For a day close that was forgotten. 0 means only at the day close." />
                    <x-input label="Warn when SMS credit falls to" name="low_credit_threshold" type="number" min="0"
                             hint="Empty uses the platform's figure ({{ $credit?->threshold ?? 100 }})" />
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" class="mt-1" wire:model="guardians_of_minors">
                        <span>Tell the parents when a child gives, unless other people are named for that child</span></label>
                    <x-input label="A child is anyone younger than" name="minor_age" type="number" min="10" max="25" />
                    <x-input label="Line at the foot of a printed receipt" name="receipt_footer" class="md:col-span-2" />
                </div>
                <button type="submit" class="btn">Save</button>
            </form>

            <form wire:submit="requestSenderId" class="card space-y-3">
                <h2 class="h2">SMS sender ID</h2>
                <p class="hint">The name a giver sees as the sender of the church's SMS, up to 11 letters and digits. The SMS provider has to register it, so the platform approves it first.</p>
                <div class="flex flex-wrap items-end gap-3">
                    <x-input label="The church's own sender ID" name="sender_id" maxlength="11" placeholder="MIKOCHENI" />
                    <button type="submit" class="btn">Ask for approval</button>
                </div>
                <p class="text-sm">
                    @if ($sender)
                        {{ $sender->sender_id }}:
                        <span class="{{ ['approved' => 'badge-green', 'rejected' => 'badge-red'][$sender->status] ?? 'badge-amber' }}">{{ ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected'][$sender->status] }}</span>
                        @if ($sender->review_note) {{ $sender->review_note }} @endif
                    @endif
                    @if (! $sender || $sender->status !== 'approved')
                        Messages go out under {{ $platformSender ? 'the platform\'s name, '.$platformSender : 'the SMS provider\'s own name' }}.
                    @endif
                </p>
            </form>
        </div>

        <div class="space-y-4">
            <section class="card" data-test="setup">
                <h2 class="h2 mb-2">Ready for work?</h2>
                <ul class="space-y-1 text-sm">
                    @foreach (Labels::SETUP_ITEM as $key => $label)
                        <li class="flex items-start gap-2">
                            <span class="{{ $status[$key] ? 'text-teal-700' : 'text-red-700' }}" aria-hidden="true">{{ $status[$key] ? '✓' : '✗' }}</span>
                            <span>{{ $label }} <span class="sr-only">{{ $status[$key] ? '(in place)' : '(missing)' }}</span></span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-sm font-medium {{ $status['ready_for_first_receipt'] ? 'text-teal-800' : 'text-red-700' }}">
                    {{ $status['ready_for_first_receipt'] ? 'The church can issue receipts.' : 'The church cannot issue receipts yet.' }}
                </p>
                <p class="mt-2 text-sm">
                    <a class="link" href="{{ route('money-accounts.index') }}">Money accounts ({{ $status['money_accounts'] }})</a>
                    @unless ($status['bank_or_mobile_money_account']) <span class="text-slate-600">· no bank or mobile money account yet</span> @endunless
                </p>
            </section>

            <section class="card">
                <h2 class="h2 mb-2">From the platform</h2>
                <ul class="space-y-2 text-sm">
                    @forelse ($subscriptions as $subscription)
                        <li>
                            <strong>{{ $subscription->service_name }}</strong>
                            <span class="{{ $subscription->in_service_today ? 'badge-green' : 'badge-red' }}">{{ Labels::SUBSCRIPTION_STATUS[$subscription->effective_status] ?? $subscription->effective_status }}</span><br>
                            <span class="text-slate-600">{{ $subscription->plan_name }} ·
                                {{ $subscription->ends_on ? 'until '.Carbon::parse($subscription->ends_on)->format('j M Y') : 'no end date' }}
                                @if ($subscription->days_left !== null && $subscription->days_left <= 14) ({{ $subscription->days_left }} days left) @endif</span>
                        </li>
                    @empty
                        <li class="text-red-700">No subscription.</li>
                    @endforelse
                    <li><strong>SMS credit</strong> {{ number_format($credit?->balance ?? 0) }} left, {{ number_format($credit?->used_this_month ?? 0) }} used this month</li>
                </ul>
                <p class="hint mt-2">Subscriptions and SMS credit are arranged with the platform.</p>
            </section>

            <section class="card">
                <h2 class="h2 mb-2">Fiscal years</h2>
                <ul class="space-y-1 text-sm">
                    @foreach ($fiscalYears as $year)
                        <li>{{ $year->name }}: {{ Carbon::parse($year->start_date)->format('j M Y') }} to {{ Carbon::parse($year->end_date)->format('j M Y') }}
                            <span class="badge">{{ $year->status }}</span></li>
                    @endforeach
                </ul>
                <p class="hint mt-2">The next year is created by itself before the present one ends.</p>
            </section>
        </div>
    </div>
</div>
