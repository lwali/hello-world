@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('people.index') }}">{{ __('People') }}</a></p>
        <h1 class="h1">{{ __('Receipt SMS for many people') }}</h1>
        <p class="hint">{{ __('Everyone with a mobile phone on record gets an SMS when a receipt is issued in their name, whether they get paper receipts or not. Here it is switched off, or back on, for many people at once. For one person, use Receipt messages on that person\'s own page.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if (! $hasService)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert" data-test="no-service">{{ __('This church does not have the SMS service yet, so no receipt messages go out by SMS. The platform admin adds it under Churches and subscriptions.') }}</p>
    @endif

    <form wire:submit="save" class="card max-w-3xl space-y-5 text-sm">
        <p data-test="now">{{ __('On now for :on of :people active people.', ['on' => number_format($counts->switched_on), 'people' => number_format($counts->people)]) }}</p>

        <fieldset class="space-y-1">
            <legend class="label">{{ __('1. What to do') }}</legend>
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="turn" value="on"> {{ __('Switch receipt messages by SMS on') }}</label>
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="turn" value="off"> {{ __('Switch receipt messages by SMS off') }}</label>
        </fieldset>

        <fieldset class="space-y-1">
            <legend class="label">{{ __('2. For whom') }}</legend>
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="who" value="members"> {{ __('Members on the church\'s roll') }}</label>
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="who" value="everyone"> {{ __('Everyone active, visitors and children too') }}</label>
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="who" value="groups"> {{ __('The people of some groups') }}</label>

            @if ($who === 'groups')
                <div class="pl-6" data-test="groups">
                    @forelse ($groups as $type => $list)
                        <p class="mt-2 text-xs font-medium uppercase tracking-wide text-slate-500">{{ __($type) }}</p>
                        <div class="mt-1 grid gap-x-4 gap-y-1 sm:grid-cols-2">
                            @foreach ($list as $group)
                                <label class="flex items-center gap-2" wire:key="g-{{ $group->id }}"><input type="checkbox" value="{{ $group->id }}" wire:model.live="groupIds"> {{ $group->name }}</label>
                            @endforeach
                        </div>
                    @empty
                        <p class="mt-1 text-slate-600">{{ __('The church has no groups yet.') }}</p>
                    @endforelse
                </div>
            @endif
        </fieldset>

        @if ($turn === 'on')
            <label class="flex items-start gap-2"><input type="checkbox" class="mt-1" wire:model.live="includeSwitchedOff">
                <span>{{ __('Also people for whom it was switched off before') }}
                    <span class="block text-slate-500">{{ __('They may have switched it off themselves in the member app.') }}</span></span></label>
        @endif

        @if ($preview)
            <div class="rounded-md border border-slate-200 p-3" data-test="preview">
                <h2 class="h2">{{ __('3. What will change') }}</h2>
                <p class="mt-1">
                    @if ($turn === 'on')
                        {{ trans_choice('It will be switched on for :count person.|It will be switched on for :count people.', $preview->will_change, ['count' => number_format($preview->will_change)]) }}
                    @else
                        {{ trans_choice('It will be switched off for :count person.|It will be switched off for :count people.', $preview->will_change, ['count' => number_format($preview->will_change)]) }}
                    @endif
                </p>
                @php
                    $stay = array_filter(['already' => $turn === 'on' ? $preview->already : 0, 'no_phone' => $preview->no_phone, 'bad_phone' => $preview->bad_phone, 'opted_out' => $preview->opted_out, 'switched_off' => $preview->switched_off]);
                @endphp
                @if ($stay)
                    <p class="mt-1 text-slate-600">{{ __('Left as they are:') }} {{ collect($stay)->map(fn ($count, $reason) => number_format($count).' '.Labels::of('RECEIPT_SMS_STAYS', $reason))->implode(', ') }}.</p>
                @endif
                @if ($turn === 'on' && $preview->shared_phone)
                    <p class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-amber-900" role="alert" data-test="shared">{{ trans_choice(':count of them has the same phone number as someone else on record. What that person gives will be read on that shared phone. Check the number first.|:count of them have the same phone number as someone else on record. What each one gives will be read on that shared phone. Check the numbers first.', $preview->shared_phone, ['count' => number_format($preview->shared_phone)]) }}</p>
                @endif
                @if ($turn === 'on')
                    <p class="hint mt-2">{{ __('Nothing is sent now; each receipt issued afterwards sends an SMS and uses the church\'s SMS units.') }}</p>
                @endif
            </div>
        @endif

        @error('database') <p class="error" role="alert" data-test="refusal">{{ $message }}</p> @enderror

        <button type="submit" class="btn" wire:loading.attr="disabled" @disabled(! $preview || $preview->will_change === 0 || ($turn === 'on' && ! $hasService))
                @if ($preview) wire:confirm="{{ $turn === 'on'
                    ? trans_choice('Switch receipt messages by SMS on for :count person?|Switch receipt messages by SMS on for :count people?', $preview->will_change, ['count' => number_format($preview->will_change)])
                    : trans_choice('Switch receipt messages by SMS off for :count person?|Switch receipt messages by SMS off for :count people?', $preview->will_change, ['count' => number_format($preview->will_change)]) }}" @endif>
            {{ $turn === 'on' ? __('Switch on') : __('Switch off') }}
        </button>
    </form>
</div>
