{{--
    A plain bar chart in CSS, the one on the student page: no script, no library.

    $bars is a list of ['label' => short axis text, 'value' => number,
    'title' => hover text]. Zero bars are drawn as a faint stub so a quiet day
    still reads as a day. `labels` = 'ends' prints only the first and last axis
    labels (for long runs of days); 'all' prints every one.
--}}
@props(['bars', 'label' => 'Bar chart', 'labels' => 'all', 'height' => 'h-32'])

@php
    $max = max(1, collect($bars)->max('value'));
@endphp

<div {{ $attributes->class('px-4 pt-4 pb-2') }}>
    <div class="flex {{ $height }} items-end gap-1" role="img" aria-label="{{ $label }}">
        @foreach ($bars as $bar)
            <div class="group relative flex h-full flex-1 items-end" title="{{ $bar['title'] ?? $bar['label'].': '.$bar['value'] }}">
                <div class="w-full rounded-t {{ $bar['value'] > 0 ? 'bg-violet-500 group-hover:bg-violet-600' : 'bg-slate-100' }}"
                     style="height: {{ $bar['value'] > 0 ? max(4, (int) round($bar['value'] / $max * 100)) : 2 }}%"></div>
            </div>
        @endforeach
    </div>
    @if ($labels === 'ends' && count($bars) > 0)
        <div class="mt-1 flex justify-between text-xs text-slate-500">
            <span>{{ $bars[0]['label'] }}</span>
            <span>{{ $bars[count($bars) - 1]['label'] }}</span>
        </div>
    @elseif ($labels === 'all')
        <div class="mt-1 flex gap-1 text-[10px] text-slate-500">
            @foreach ($bars as $bar)
                <span class="flex-1 truncate text-center">{{ $bar['label'] }}</span>
            @endforeach
        </div>
    @endif
</div>
