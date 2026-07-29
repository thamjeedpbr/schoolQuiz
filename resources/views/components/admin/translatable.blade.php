{{--
    A bilingual field: one input per supported locale, posting name[ml] and
    name[en]. Used for interface labels - class names, subject names and the like -
    which are stored as a single JSON column.

    Questions do NOT use this: a question is written in one medium, and its
    Malayalam and English versions are separate records.
--}}
@props([
    'name',
    'label' => null,
    'value' => [],
])

@php
    $label ??= str($name)->replace('_', ' ')->title()->value();
    $current = old($name, $value);
    $current = is_array($current) ? $current : [];
    $localeNames = ['ml' => 'Malayalam', 'en' => 'English'];
@endphp

<div>
    <span class="block text-sm font-medium text-slate-700">{{ $label }}</span>

    <div class="mt-1 grid gap-2 sm:grid-cols-2">
        @foreach (config('quiz.locales') as $locale)
            @php $field = "{$name}.{$locale}"; @endphp
            <div>
                <input type="text" name="{{ $name }}[{{ $locale }}]"
                       value="{{ $current[$locale] ?? '' }}"
                       placeholder="{{ $localeNames[$locale] ?? strtoupper($locale) }}"
                       class="block w-full rounded border px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400 {{ $errors->has($field) ? 'border-rose-400' : 'border-slate-300' }}">
                <p class="mt-0.5 text-xs text-slate-400">{{ $localeNames[$locale] ?? $locale }}</p>
                @error($field)
                    <p class="text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </div>
        @endforeach
    </div>
</div>
