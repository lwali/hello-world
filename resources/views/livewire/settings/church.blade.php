@use('App\Support\Labels')
@use('Illuminate\Support\Carbon')
<div>
    <h1 class="h1 mb-4">{{ __('Church settings') }}</h1>
    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <form wire:submit="saveDetails" class="card space-y-4">
                <h2 class="h2">{{ __('The church') }}</h2>
                <div class="grid gap-4 md:grid-cols-2">
                    <x-input label="Name" name="f.name" hint="As it appears on receipts and messages" />
                    <x-input label="Language of the church" name="default_language" :options="Labels::LANGUAGE"
                             hint="Paper receipts and messages are in this language. The screens follow it too, unless a user chooses another." />
                    <x-input label="Phone" name="f.phone" type="tel" />
                    <x-input label="Email" name="f.email" type="email" />
                    <x-input label="Address" name="f.address_line1" />
                    <x-input label="Address, second line" name="f.address_line2" />
                    <x-input label="City or town" name="f.city" />
                    <x-input label="Region" name="f.region" />
                </div>
                <p class="hint">
                    {{ __('Code :code · :conference · currency :currency · time zone :timezone.', ['code' => $church->code, 'conference' => $church->conference ?: __('no conference set'), 'currency' => $church->currency_code, 'timezone' => $church->timezone]) }}
                    {{ __('These are changed by the platform admin.') }}
                </p>
                @if ($conferenceUsers)
                    <p class="hint" data-test="conference-users">
                        {{ __('At the conference, these people see this church\'s totals in the conference\'s reports (tithe, conference offerings, the total received for the church\'s own funds, remittances and membership): :names. They see no giver\'s name, and nothing of what the church spends or holds.', ['names' => collect($conferenceUsers)->map(fn ($user) => $user->full_name.' ('.$user->organization_name.')')->implode(', ')]) }}
                    </p>
                @endif
                <button type="submit" class="btn">{{ __('Save') }}</button>
            </form>

            <form wire:submit="saveSettings" class="card space-y-4">
                <h2 class="h2">{{ __('Receipt messages') }}</h2>
                <fieldset class="space-y-1 text-sm">
                    <legend class="label">{{ __('When a giver\'s message goes out') }}</legend>
                    <label class="flex items-start gap-2"><input type="radio" class="mt-1" wire:model="send_mode" value="teller_close">
                        <span>{{ __('When the teller\'s Sabbath close is approved. A receipt voided before then sends nothing.') }}</span></label>
                    <label class="flex items-start gap-2"><input type="radio" class="mt-1" wire:model="send_mode" value="immediate">
                        <span>{{ __('As soon as the receipt is issued.') }}</span></label>
                </fieldset>
                <div class="grid gap-4 md:grid-cols-2">
                    <x-input label="Send waiting messages by themselves after this many hours" name="auto_release_hours" type="number" min="0"
                             hint="For a Sabbath close that was forgotten. 0 means only when the close is approved." />
                    <x-input label="Warn when SMS credit falls to" name="low_credit_threshold" type="number" min="0"
                             hint="{{ __('Empty uses the platform\'s figure (:count)', ['count' => $credit?->threshold ?? 100]) }}" />
                    {{-- WhatsApp units are kept apart from SMS credit, so they have their own figure --}}
                    @if ($whatsappCredit?->has_service || $whatsapp_low_threshold !== '')
                        <x-input label="Warn when WhatsApp units fall to" name="whatsapp_low_threshold" type="number" min="0"
                                 hint="{{ __('Empty uses the platform\'s figure (:count)', ['count' => $platformWhatsappThreshold]) }}" />
                    @endif
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" class="mt-1" wire:model="guardians_of_minors">
                        <span>{{ __('Tell the parents when a child gives, unless other people are named for that child') }}</span></label>
                    <x-input label="A child is anyone younger than" name="minor_age" type="number" min="10" max="25" />
                    <x-input label="Line at the foot of a printed receipt" name="receipt_footer" class="md:col-span-2" />
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" class="mt-1" wire:model="member_signup">
                        <span>{{ __('Members may sign up in the member app alone, with a code sent to their phone') }}</span></label>
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" class="mt-1" wire:model="member_edit_contact">
                        <span>{{ __('Members may change their own contact details in the member app (not their names or mobile number)') }}</span></label>
                </div>
                <button type="submit" class="btn">{{ __('Save') }}</button>
            </form>

            <form wire:submit="requestSenderId" class="card space-y-3">
                <h2 class="h2">{{ __('SMS sender ID') }}</h2>
                <p class="hint">{{ __('The name a giver sees as the sender of the church\'s SMS, up to 11 letters and digits. The SMS provider has to register it, so the platform approves it first.') }}</p>
                <div class="flex flex-wrap items-end gap-3">
                    <x-input label="The church's own sender ID" name="sender_id" maxlength="11" placeholder="{{ __('MIKOCHENI') }}" />
                    <button type="submit" class="btn">{{ __('Ask for approval') }}</button>
                </div>
                <p class="text-sm">
                    @if ($sender)
                        {{ $sender->sender_id }}:
                        <span class="{{ ['approved' => 'badge-green', 'rejected' => 'badge-red'][$sender->status] ?? 'badge-amber' }}">{{ ['pending' => __('Waiting for approval'), 'approved' => __('Approved'), 'rejected' => __('Rejected')][$sender->status] }}</span>
                        @if ($sender->review_note) {{ $sender->review_note }} @endif
                    @endif
                    @if (! $sender || $sender->status !== 'approved')
                        {{ $platformSender ? __('Messages go out under the platform\'s name, :name.', ['name' => $platformSender]) : __('Messages go out under the SMS provider\'s own name.') }}
                    @endif
                </p>
            </form>
        </div>

        <div class="space-y-4">
            <section class="card" data-test="setup">
                <h2 class="h2 mb-2">{{ __('Ready for work?') }}</h2>
                <ul class="space-y-1 text-sm">
                    @foreach (Labels::SETUP_ITEM as $key => $label)
                        <li class="flex items-start gap-2">
                            <span class="{{ $status[$key] ? 'text-teal-700' : 'text-red-700' }}" aria-hidden="true">{{ $status[$key] ? '✓' : '✗' }}</span>
                            <span>{{ __($label) }} <span class="sr-only">{{ $status[$key] ? __('(in place)') : __('(missing)') }}</span></span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-sm font-medium {{ $status['ready_for_first_receipt'] ? 'text-teal-800' : 'text-red-700' }}">
                    {{ $status['ready_for_first_receipt'] ? __('The church can issue receipts.') : __('The church cannot issue receipts yet.') }}
                </p>
                <p class="mt-2 text-sm">
                    <a class="link" href="{{ route('money-accounts.index') }}">{{ __('Money accounts') }} ({{ $status['money_accounts'] }})</a>
                    @unless ($status['bank_or_mobile_money_account']) <span class="text-slate-600">{{ __('· no bank or mobile money account yet') }}</span> @endunless
                </p>
            </section>

            <section class="card">
                <h2 class="h2 mb-2">{{ __('From the platform') }}</h2>
                <ul class="space-y-2 text-sm">
                    @forelse ($subscriptions as $subscription)
                        <li>
                            <strong>{{ $subscription->service_name }}</strong>
                            <span class="{{ $subscription->in_service_today ? 'badge-green' : 'badge-red' }}">{{ Labels::of('SUBSCRIPTION_STATUS', $subscription->effective_status) ?? $subscription->effective_status }}</span><br>
                            <span class="text-slate-600">{{ $subscription->plan_name }} ·
                                {{ $subscription->ends_on ? __('until :date', ['date' => Labels::day($subscription->ends_on)]) : __('no end date') }}
                                @if ($subscription->days_left !== null && $subscription->days_left <= 14) ({{ __(':count days left', ['count' => $subscription->days_left]) }}) @endif</span>
                        </li>
                    @empty
                        <li class="text-red-700">{{ __('No subscription.') }}</li>
                    @endforelse
                    <li><strong>{{ __('SMS credit') }}</strong> {{ __(':left left, :used used this month', ['left' => number_format($credit?->balance ?? 0), 'used' => number_format($credit?->used_this_month ?? 0)]) }}</li>
                    @if ($whatsappCredit?->has_service || ($whatsappCredit?->balance ?? 0) !== 0)
                        <li><strong>{{ __('WhatsApp units') }}</strong> {{ __(':left left, :used used this month', ['left' => number_format($whatsappCredit->balance), 'used' => number_format($whatsappCredit->used_this_month ?? 0)]) }}</li>
                    @endif
                </ul>
                <p class="hint mt-2">{{ __('Subscriptions and SMS credit are arranged with the platform.') }}</p>
            </section>

            <section class="card">
                <h2 class="h2 mb-2">{{ __('Fiscal years') }}</h2>
                <ul class="space-y-1 text-sm">
                    @foreach ($fiscalYears as $year)
                        <li>{{ $year->name }}: {{ __(':from to :to', ['from' => Labels::day($year->start_date), 'to' => Labels::day($year->end_date)]) }}
                            <span class="badge">{{ __(ucfirst($year->status)) }}</span></li>
                    @endforeach
                </ul>
                <p class="hint mt-2">{{ __('The next year is created by itself before the present one ends.') }}</p>
            </section>
        </div>
    </div>
</div>
