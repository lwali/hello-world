<div class="space-y-4">
    <h1 class="text-lg font-semibold">{{ __('Choose a church') }}</h1>

    @forelse ($churches as $id => $name)
        <button type="button" wire:click="choose('{{ $id }}')" wire:key="{{ $id }}"
                class="block w-full rounded-md border px-4 py-3 text-left hover:bg-slate-50 {{ $id === $current ? 'border-teal-600 bg-teal-50' : 'border-slate-300' }}">
            {{ $name }}
            @if ($id === $current) <span class="text-sm text-teal-800">{{ __('(current)') }}</span> @endif
        </button>
    @empty
        <p class="text-slate-700">{{ __('Your login is not linked to any church. Ask a church Administrator to add you.') }}</p>
    @endforelse

    <form method="POST" action="{{ route('logout') }}" class="text-center text-sm">
        @csrf
        <button type="submit" class="link">{{ __('Sign out') }}</button>
    </form>
</div>
