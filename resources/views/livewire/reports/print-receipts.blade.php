<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('reports.index') }}">{{ __('Reports') }}</a></p>
        <h1 class="h1">{{ __('Print receipts') }}</h1>
        <p class="hint">{{ __('The paper receipts of a period, one after the other. A voided receipt is left out, and every copy is recorded.') }}
            {{ __('To keep them as a file, choose "Save as PDF" where the browser asks for the printer.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <form wire:submit="prepare" class="card space-y-3">
        <div class="grid gap-3 sm:grid-cols-3">
            <x-input label="From date" name="from" type="date" />
            <x-input label="To date" name="to" type="date" />
            @if ($supervises)
                <x-input label="Teller" name="teller" :options="$tellers" empty="Every teller" />
            @endif
        </div>
        <x-input label="Which receipts" name="which" :options="$choices" />
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="closedDaysOnly"> {{ __('Only days the teller has closed') }}</label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="includePrinted"> {{ __('Also receipts that were printed before (they print as a copy)') }}</label>
        @if ($includePrinted)
            <x-input label="Why they are printed again" name="reason" />
        @endif
        <button type="submit" class="btn">{{ __('Prepare the receipts') }}</button>
        @unless ($supervises)
            <p class="hint">{{ __('You print your own receipts. A supervisor prints any teller\'s.') }}</p>
        @endunless
    </form>

    @if ($printUrl)
        <div class="card mt-4" data-test="ready">
            <p>{{ trans_choice(':count receipt is ready.|:count receipts are ready.', $count, ['count' => $count]) }}</p>
            <p class="mt-2"><a class="btn" href="{{ $printUrl }}" target="_blank" rel="noopener">{{ __('Open the paper receipts to print') }}</a></p>
        </div>
    @endif
</div>
