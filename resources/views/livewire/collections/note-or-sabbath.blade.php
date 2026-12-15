@use('App\Support\Labels')
{{-- The note and the other Sabbath, in a panel that opens over the page. Shared by the Issue a receipt and Quick receipt screens. --}}
<details class="relative text-sm" title="{{ __('It will be reported on Sabbath :date.', ['date' => Labels::date($comingSabbath)]) }}">
    <summary class="link" tabindex="-1">{{ __('Note or another Sabbath') }}</summary>
    <div class="absolute bottom-full left-0 z-20 mb-2 w-[28rem] max-w-[80vw] space-y-3 rounded-md border border-slate-300 bg-white p-3 shadow-lg">
        <p class="text-xs text-slate-600">{{ __('It will be reported on Sabbath :date.', ['date' => Labels::date($comingSabbath)]) }}</p>
        <x-input label="Note (optional)" name="notes" />
        @if ($canChooseSabbath)
            <x-input label="Report on another Sabbath (optional)" name="reportDate" type="date" live />
            <x-input label="Why another Sabbath" name="reportReason" />
        @endif
    </div>
</details>
