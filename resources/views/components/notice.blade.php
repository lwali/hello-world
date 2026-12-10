@props(['notice' => null])

{{-- What was just done, or the database's own words when it refused. --}}
@error('database')
    <p class="mb-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-800" role="alert" data-test="refusal">{{ $message }}</p>
@enderror

@if ($notice)
    <p class="mb-4 rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-900" role="status" data-test="notice">{{ $notice }}</p>
@endif
