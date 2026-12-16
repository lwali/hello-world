@props(['id'])
{{-- A person's name: a link to their page for who may open it (members.view), the plain name for everyone else. --}}
@can('members.view')<a {{ $attributes->class('link') }} href="{{ route('people.show', $id) }}">{{ $slot }}</a>@else<span {{ $attributes }}>{{ $slot }}</span>@endcan
