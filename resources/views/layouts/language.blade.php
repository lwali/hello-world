{{--
    The language switch, on every screen (the frame and the sign-in pages).
    Each language is named in its own language. A signed-in user's choice is
    remembered by the database; before sign-in a cookie remembers it.
--}}
<div class="flex items-center gap-2" data-test="language-switch">
    @foreach (\App\Support\Language::NAMES as $code => $name)
        @if ($code === app()->getLocale())
            <span class="font-semibold" aria-current="true" lang="{{ $code }}">{{ $name }}</span>
        @else
            <form method="POST" action="{{ route('language', $code) }}">
                @csrf
                <button type="submit" class="underline" lang="{{ $code }}">{{ $name }}</button>
            </form>
        @endif
    @endforeach
</div>
