<div class="space-y-4">
    @if ($churches)
        <h1 class="text-lg font-semibold">{{ __('Choose a church') }}</h1>
        @foreach ($churches as $row)
            <button type="button" wire:click="choose('{{ $row->church_id }}')" wire:key="{{ $row->church_id }}"
                    class="block w-full rounded-md border px-4 py-3 text-left hover:bg-slate-50 {{ $row->church_id === $current ? 'border-teal-600 bg-teal-50' : 'border-slate-300' }}">
                {{ $row->church_name }}
                <span class="block text-sm text-slate-600">{{ $row->person_name }}</span>
            </button>
        @endforeach
    @else
        <h1 class="text-lg font-semibold">{{ __('Waiting for the church office') }}</h1>
        <p class="text-slate-700" data-test="waiting">{{ __('Your phone number is confirmed. The church office still has to link it to your record. Once they have, sign in here and you will see your giving.') }}</p>
        <p class="text-sm text-slate-600">{{ __('If this takes long, ask the church Clerk or the treasury office.') }}</p>
    @endif

    <form method="POST" action="{{ route('member.logout') }}" class="text-center text-sm">
        @csrf
        <button type="submit" class="link">{{ __('Sign out') }}</button>
    </form>
</div>
