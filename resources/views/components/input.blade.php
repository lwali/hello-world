@props(['label', 'name', 'type' => 'text', 'hint' => null, 'options' => null, 'empty' => null, 'live' => false])

{{--
    One labelled form field bound to a Livewire property. With "options" it is a select.
    The label, hint, empty choice, placeholder and each option are written in English and
    shown in the user's language (lang/sw.json); text that has no translation, such as a
    person's or an account's name, is shown as it is.
--}}
@php
    $id = 'f-'.str_replace(['.', '_'], '-', $name);
    if ($attributes->has('placeholder')) {
        $attributes['placeholder'] = __($attributes->get('placeholder'));
    }
@endphp
<div {{ $attributes->only('class') }}>
    <label for="{{ $id }}" class="label">{{ __($label) }}</label>
    @if ($options !== null)
        <select id="{{ $id }}" class="field-sm" @if ($live) wire:model.live="{{ $name }}" @else wire:model="{{ $name }}" @endif {{ $attributes->except('class') }}>
            @if ($empty !== null) <option value="">{{ __($empty) }}</option> @endif
            @foreach ($options as $value => $text)
                <option value="{{ $value }}">{{ __((string) $text) }}</option>
            @endforeach
        </select>
    @elseif ($type === 'textarea')
        <textarea id="{{ $id }}" class="field-sm" rows="3" wire:model="{{ $name }}" {{ $attributes->except('class') }}></textarea>
    @else
        <input id="{{ $id }}" type="{{ $type }}" class="field-sm" @if ($live) wire:model.live.debounce.300ms="{{ $name }}" @else wire:model="{{ $name }}" @endif {{ $attributes->except('class') }}>
    @endif
    @if ($hint) <p class="mt-1 text-xs text-slate-500">{{ __($hint) }}</p> @endif
    @error($name) <p class="error" role="alert">{{ $message }}</p> @enderror
</div>
