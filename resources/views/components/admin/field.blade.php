{{--
    One form field, any type. Every admin form is built from this, so labels,
    error styling and old-input restoration behave the same everywhere.
--}}
@props([
    'name',
    'label' => null,
    'type' => 'text',
    'value' => null,
    'options' => [],
    'help' => null,
    'required' => false,
    'placeholder' => '— none —',
    'rows' => 4,
])

@php
    $label ??= str($name)->replace(['_', '.'], ' ')->title()->value();
    $current = old($name, $value);
    $hasError = $errors->has($name);
    $base = 'mt-1 block w-full rounded border px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400 '
        . ($hasError ? 'border-rose-400' : 'border-slate-300');
@endphp

<div>
    @if ($type !== 'checkbox')
        <label for="{{ $name }}" class="block text-sm font-medium text-slate-700">
            {{ $label }}
            @if ($required)<span class="text-rose-500">*</span>@endif
        </label>
    @endif

    @if ($type === 'textarea')
        <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $rows }}"
                  class="{{ $base }}">{{ $current }}</textarea>

    @elseif ($type === 'select')
        <select id="{{ $name }}" name="{{ $name }}" class="{{ $base }}">
            @unless ($required)
                <option value="">{{ $placeholder }}</option>
            @endunless
            @foreach ($options as $optionValue => $optionLabel)
                <option value="{{ $optionValue }}" @selected((string) $current === (string) $optionValue)>
                    {{ $optionLabel }}
                </option>
            @endforeach
        </select>

    @elseif ($type === 'checkbox')
        <label class="inline-flex items-center gap-2 mt-1">
            {{-- Hidden first so an unchecked box still posts a value. --}}
            <input type="hidden" name="{{ $name }}" value="0">
            <input type="checkbox" id="{{ $name }}" name="{{ $name }}" value="1"
                   @checked((bool) $current)
                   class="rounded border-slate-300 text-slate-800 focus:ring-slate-400">
            <span class="text-sm text-slate-700">{{ $label }}</span>
        </label>

    @else
        <input type="{{ $type }}" id="{{ $name }}" name="{{ $name }}"
               value="{{ $current }}" class="{{ $base }}">
    @endif

    @if ($help)
        <p class="mt-1 text-xs text-slate-500">{{ $help }}</p>
    @endif

    @error($name)
        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
    @enderror
</div>
