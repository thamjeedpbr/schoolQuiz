{{--
    Headline enrolment figures over whatever the listing's filters left: one
    tile per figure, then the same numbers as a funnel so the drop from
    registered to joined to paid is visible at a glance.

    $totals comes from App\Services\Reports\Enrolment::totals().
--}}
@props([
    'totals',
    'enrolment',
    'places' => 'places',
])

@php
    use App\Services\Reports\Enrolment;

    $n = fn (int $v): string => number_format($v);
    $registered = $totals['registered'];
    $help = [
        'registered' => 'Student profiles naming '.($places === 'schools' ? 'one of these schools' : "one of these {$places}"),
        'joined' => 'Registered and answered at least one question',
        'paid' => 'On a paid plan that is still running',
        'trial' => 'Inside the free trial',
        'active' => $enrolment->activeDays === 1
            ? 'Answered or signed in during the last 24 hours'
            : "Answered or signed in during the last {$enrolment->activeDays} days",
    ];
    $colour = [
        'registered' => ['text-slate-900', 'bg-slate-700'],
        'joined' => ['text-sky-700', 'bg-sky-500'],
        'paid' => ['text-emerald-700', 'bg-emerald-500'],
        'trial' => ['text-amber-700', 'bg-amber-400'],
        'active' => ['text-violet-700', 'bg-violet-500'],
    ];
@endphp

<div class="grid gap-3 grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
    <div class="rounded border border-slate-200 bg-white p-4 shadow-sm">
        <div class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ ucfirst($places) }}</div>
        <div class="mt-1 text-2xl font-semibold text-slate-900">{{ $n($totals['places']) }}</div>
        <div class="mt-1 text-xs text-slate-400">{{ $n($totals['places_with_students']) }} with at least one student</div>
    </div>
    @foreach (Enrolment::FIGURES as $key => $label)
        <div class="rounded border border-slate-200 bg-white p-4 shadow-sm">
            <div class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ $label }}</div>
            <div class="mt-1 text-2xl font-semibold {{ $colour[$key][0] }}">
                {{ $n($totals[$key]) }}
                @if ($key !== 'registered' && ($pct = Enrolment::percent($totals[$key], $registered)) !== null)
                    <span class="text-sm font-normal text-slate-400">{{ $pct }}</span>
                @endif
            </div>
            <div class="mt-1 text-xs text-slate-400">{{ $help[$key] }}</div>
        </div>
    @endforeach
</div>

@if ($registered > 0)
    <div class="bg-white border border-slate-200 rounded shadow-sm p-4 space-y-2">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-sm font-semibold text-slate-800">From registered to paying</h2>
            @if ($enrolment->from || $enrolment->to)
                <p class="text-xs text-slate-500">
                    Students registered
                    @if ($enrolment->from) from {{ $enrolment->from->format('j M Y') }} @endif
                    @if ($enrolment->to) to {{ $enrolment->to->format('j M Y') }} @endif
                </p>
            @endif
        </div>
        @foreach (Enrolment::FIGURES as $key => $label)
            @php $width = $registered > 0 ? max(0.5, $totals[$key] / $registered * 100) : 0; @endphp
            <div class="grid grid-cols-[6rem_1fr_6rem] items-center gap-3 text-sm">
                <span class="text-slate-600">{{ $label }}</span>
                <div class="h-3 rounded bg-slate-100 overflow-hidden">
                    <div class="h-3 rounded {{ $colour[$key][1] }}" style="width: {{ $totals[$key] > 0 ? $width : 0 }}%"></div>
                </div>
                <span class="text-right tabular-nums text-slate-700">
                    {{ $n($totals[$key]) }}
                    <span class="text-xs text-slate-400">{{ Enrolment::percent($totals[$key], $registered) }}</span>
                </span>
            </div>
        @endforeach
    </div>
@endif
