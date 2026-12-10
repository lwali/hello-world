@props(['label', 'name', 'type' => 'text', 'hint' => null, 'options' => null, 'empty' => null, 'live' => false])

{{-- One labelled form field bound to a Livewire property. With "options" it is a select. --}}
@php
    $id = 'f-'.str_replace(['.', '_'], '-', $name);
@endphp
<div {{ $attributes->only('class') }}>
    <label for="{{ $id }}" class="label">{{ $label }}</label>
    @if ($options !== null)
        <select id="{{ $id }}" class="field-sm" @if ($live) wire:model.live="{{ $name }}" @else wire:model="{{ $name }}" @endif {{ $attributes->except('class') }}>
            @if ($empty !== null) <option value="">{{ $empty }}</option> @endif
            @foreach ($options as $value => $text)
                <option value="{{ $value }}">{{ $text }}</option>
            @endforeach
        </select>
    @elseif ($type === 'textarea')
        <textarea id="{{ $id }}" class="field-sm" rows="3" wire:model="{{ $name }}" {{ $attributes->except('class') }}></textarea>
    @else
        <input id="{{ $id }}" type="{{ $type }}" class="field-sm" @if ($live) wire:model.live.debounce.300ms="{{ $name }}" @else wire:model="{{ $name }}" @endif {{ $attributes->except('class') }}>
    @endif
    @if ($hint) <p class="mt-1 text-xs text-slate-500">{{ $hint }}</p> @endif
    @error($name) <p class="error" role="alert">{{ $message }}</p> @enderror
</div>
