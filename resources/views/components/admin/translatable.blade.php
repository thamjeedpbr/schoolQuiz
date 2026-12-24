{{--
    A bilingual field: one input per supported locale, posting name[ml] and
    name[en]. Used for interface labels - class names, subject names and the like -
    which are stored as a single JSON column.

    `required` marks the Malayalam box, the one every screen's rules insist on.

    Questions do NOT use this: a question is written in one medium, and its
    Malayalam and English versions are separate records.
--}}
@props([
    'name',
    'label' => null,
    'value' => [],
    'help' => null,
    'required' => false,
])

@php
    $label ??= str($name)->replace('_', ' ')->title()->value();
    $current = old($name, $value);
    $current = is_array($current) ? $current : [];
    $localeNames = ['ml' => 'Malayalam', 'en' => 'English'];
@endphp

<fieldset>
    <legend class="block text-sm font-medium text-slate-700">{{ $label }}</legend>

    <div class="mt-1 grid gap-3 sm:grid-cols-2">
        @foreach (config('quiz.locales') as $locale)
            @php $field = "{$name}.{$locale}"; @endphp
            <div>
                <label for="{{ $name }}_{{ $locale }}" class="text-xs text-slate-500">
                    {{ $localeNames[$locale] ?? strtoupper($locale) }}
                    @if ($required && $locale === 'ml')<span class="text-rose-500" title="Required">*</span>@endif
                </label>
                <input type="text" id="{{ $name }}_{{ $locale }}" name="{{ $name }}[{{ $locale }}]" lang="{{ $locale }}"
                       value="{{ $current[$locale] ?? '' }}"
                       @if ($errors->has($field)) aria-invalid="true" @endif
                       class="input mt-0.5 {{ $errors->has($field) ? 'input-error' : '' }}">
                @error($field)
                    <p class="mt-1 text-xs font-medium text-rose-600">{{ $message }}</p>
                @enderror
            </div>
        @endforeach
    </div>

    @if ($help)
        <p class="mt-1 text-xs text-slate-500">{{ $help }}</p>
    @endif
</fieldset>
