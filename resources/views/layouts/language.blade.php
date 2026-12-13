{{--
    The language switch, on every screen (the frame and the sign-in pages).
    Each language is named in its own language. A signed-in user's choice is
    remembered by the database; before sign-in a cookie remembers it.
--}}
<div class="flex items-center gap-1" data-test="language-switch">
    @foreach (\App\Support\Language::NAMES as $code => $name)
        @if ($code === app()->getLocale())
            <span class="px-2 font-bold" aria-current="true" lang="{{ $code }}">{{ $name }}</span>
        @else
            <form method="POST" action="{{ route('language', $code) }}">
                @csrf
                <button type="submit" class="rounded px-2 py-1 font-medium underline decoration-current/40 underline-offset-4 hover:decoration-current" lang="{{ $code }}">{{ $name }}</button>
            </form>
        @endif
    @endforeach
</div>
