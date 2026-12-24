{{--
    One form field, any type. Every admin form is built from this, so labels,
    error styling and old-input restoration behave the same everywhere.

    Any other attribute (step, min, max, autocomplete, inputmode…) lands on the
    control itself.
--}}
@props([
    'name',
    'label' => null,
    'type' => 'text',
    'value' => null,
    'options' => [],
    'help' => null,
    'required' => false,
    'placeholder' => null,
    'rows' => 4,
])

@php
    $label ??= str($name)->replace(['_', '.'], ' ')->title()->value();
    $current = old($name, $value);
    $hasError = $errors->has($name);
    $base = 'input mt-1'.($hasError ? ' input-error' : '');

    // Read out with the control, not only shown beside it.
    $describedBy = implode(' ', array_filter([
        $help ? "{$name}-help" : null,
        $hasError ? "{$name}-error" : null,
    ]));
    $control = $attributes->merge(array_filter([
        'aria-describedby' => $describedBy ?: null,
        'aria-invalid' => $hasError ? 'true' : null,
        'aria-required' => $required ? 'true' : null,
    ]));

    // A record can point at something since switched off, which its dropdown no
    // longer lists. Left out, saving the form would quietly pick another one.
    $missing = $type === 'select' && filled($value) && is_scalar($value) && (string) $current === (string) $value
        && ! array_key_exists((string) $value, is_array($options) ? $options : collect($options)->all());
@endphp

<div>
    @if ($type !== 'checkbox')
        <label for="{{ $name }}" class="block text-sm font-medium text-slate-700">
            {{ $label }}
            @if ($required)<span class="text-rose-500" title="Required">*</span>@endif
        </label>
    @endif

    @if ($type === 'textarea')
        <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $rows }}" @if ($placeholder) placeholder="{{ $placeholder }}" @endif
                  {{ $control->class($base) }}>{{ $current }}</textarea>

    @elseif ($type === 'select')
        <select id="{{ $name }}" name="{{ $name }}" {{ $control->class($base) }}>
            @unless ($required)
                <option value="">{{ $placeholder ?? '— none —' }}</option>
            @endunless
            @if ($missing)
                <option value="{{ $value }}" selected>Current choice (switched off)</option>
            @endif
            @foreach ($options as $optionValue => $optionLabel)
                <option value="{{ $optionValue }}" @selected((string) $current === (string) $optionValue)>
                    {{ $optionLabel }}
                </option>
            @endforeach
        </select>

    @elseif ($type === 'checkbox')
        <label class="mt-1 inline-flex items-center gap-2">
            {{-- Hidden first so an unchecked box still posts a value. --}}
            <input type="hidden" name="{{ $name }}" value="0">
            <input type="checkbox" id="{{ $name }}" name="{{ $name }}" value="1"
                   @checked((bool) $current)
                   {{ $control->class('size-4 rounded border-slate-300') }}>
            <span class="text-sm font-medium text-slate-700">{{ $label }}</span>
        </label>

    @else
        <input type="{{ $type }}" id="{{ $name }}" name="{{ $name }}" value="{{ $current }}"
               @if ($placeholder) placeholder="{{ $placeholder }}" @endif
               {{ $control->class($base) }}>
    @endif

    @if ($help)
        <p id="{{ $name }}-help" class="mt-1 text-xs text-slate-500">{{ $help }}</p>
    @endif

    @error($name)
        <p id="{{ $name }}-error" class="mt-1 text-xs font-medium text-rose-600">{{ $message }}</p>
    @enderror
</div>
