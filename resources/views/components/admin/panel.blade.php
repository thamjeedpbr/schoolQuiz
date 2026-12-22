{{--
    A titled card: the white box with a header strip that the student page is
    built from. `aside` sits at the right of the header (a figure or a link);
    the slot is the body, edge to edge, so tables and lists fill it.
--}}
@props(['title', 'subtitle' => null, 'aside' => null])

<div {{ $attributes->class('bg-white border border-slate-200 rounded shadow-sm') }}>
    <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-baseline justify-between gap-2">
        <div>
            <h2 class="font-medium text-slate-900">{{ $title }}</h2>
            @if ($subtitle)
                <p class="text-xs text-slate-500">{{ $subtitle }}</p>
            @endif
        </div>
        @if ($aside)
            <div class="text-xs text-slate-600">{{ $aside }}</div>
        @endif
    </div>
    {{ $slot }}
</div>
