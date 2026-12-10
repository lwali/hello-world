<div>
    <h1 class="h1 mb-4">{{ __('Households') }}</h1>
    <x-notice :notice="$notice" />

    <div class="card">
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-64 flex-1">
                <label for="household-search" class="label">{{ __('Find a household') }}</label>
                <input id="household-search" type="search" class="field" wire:model.live.debounce.300ms="query" placeholder="{{ __('Part of its name') }}" autocomplete="off">
            </div>
            @if ($canManage)
                <form wire:submit="create" class="flex items-end gap-2">
                    <x-input label="New household" name="name" placeholder="{{ __('The Mushi family') }}" />
                    <button type="submit" class="btn">{{ __('Add') }}</button>
                </form>
            @endif
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="tbl">
                <thead><tr><th>{{ __('Household') }}</th><th>{{ __('Head') }}</th><th>{{ __('People') }}</th><th>{{ __('City or town') }}</th><th>{{ __('Phone') }}</th></tr></thead>
                <tbody>
                    @forelse ($households as $household)
                        <tr wire:key="h-{{ $household->id }}">
                            <td><a class="link" href="{{ route('households.show', $household->id) }}">{{ $household->name }}</a>
                                @unless ($household->is_active) <span class="badge">{{ __('Closed') }}</span> @endunless</td>
                            <td>{{ $household->head_name }}</td>
                            <td>{{ $household->members }}</td>
                            <td>{{ $household->city }}</td>
                            <td>{{ $household->phone }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-slate-600">{{ __('No households yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $households->links() }}</div>
    </div>
</div>
