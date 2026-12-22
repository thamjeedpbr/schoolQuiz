{{--
    One figure in a summary row: a small label over a big value, as on the
    student page. `hint` is an optional line under the value. Pass `size="lg"`
    for the headline row.
--}}
@props(['label', 'value', 'hint' => null, 'size' => 'sm'])

<div {{ $attributes->class(['bg-white border border-slate-200 rounded shadow-sm', $size === 'lg' ? 'p-4' : 'p-3']) }}>
    <p class="{{ $size === 'lg' ? 'text-sm' : 'text-xs' }} text-slate-500">{{ $label }}</p>
    <p class="mt-0.5 font-semibold text-slate-900 {{ $size === 'lg' ? 'text-lg' : 'text-base' }}">{{ $value }}</p>
    @if ($hint)
        <p class="mt-0.5 text-xs text-slate-500">{{ $hint }}</p>
    @endif
</div>
