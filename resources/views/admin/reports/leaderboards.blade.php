@extends('admin.layout')

@section('title', 'Leaderboards')
@section('heading', 'Leaderboards')
@section('subheading', 'Built from the daily rollup on a schedule, never computed live. The app shows each child their own exam\'s board for their own area - pick the same exam and area here to see exactly what they see.')

@php
    $when = fn ($at, $none) => $at === null ? $none : $at->diffForHumans(['short' => true]);
    // On the school board the area is the school, so it is not shown twice.
    $showSchool = $scope !== \App\Enums\RankScope::School;
    $place = fn ($entry) => $areaNames[$entry->scope_id] ?? ($entry->scope_id ? '#'.$entry->scope_id : '—');
@endphp

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
        <x-admin.field name="scope" label="Scope" type="select" required :options="$scopes" :value="$scope->value" />
        <x-admin.field name="period" label="Period" type="select" required :options="$periods" :value="$period->value" />
        @if ($scope !== \App\Enums\RankScope::Overall)
            <x-admin.field name="scope_id" label="Area" type="select" :options="$allAreas" :value="$scopeId ?: null" placeholder="Every area" />
        @endif
        <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjectOptions" :value="request('subject_id')" placeholder="All subjects" />
        <x-admin.field name="exam_category_id" label="Exam" type="select" :options="$categoryOptions" :value="request('exam_category_id')" placeholder="All exams" />
        <div class="flex items-end gap-2">
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Show</button>
            <a href="{{ route('admin.reports.leaderboards') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <x-admin.jump-links :links="array_filter(['summary' => 'Summary', 'podium' => $single ? 'Top three' : null, 'top' => $single ? 'Top 20' : null, 'board' => 'Full board'])" />

    <section id="summary" class="space-y-4 scroll-mt-16">
        <p class="text-sm text-slate-600">
            {{ $scope->label() }}@if ($scopeId) ({{ $allAreas[$scopeId] ?? '#'.$scopeId }})@endif
            &middot; {{ $period->label() }}@if ($period !== \App\Enums\RankPeriod::AllTime) &middot; {{ $periodKey }}@endif
            @if (request('exam_category_id')) &middot; {{ $categoryOptions[request('exam_category_id')] ?? '' }} @endif
            @if (request('subject_id')) &middot; {{ $subjectOptions[request('subject_id')] ?? '' }} @endif
        </p>
        <div class="grid gap-4 grid-cols-2 md:grid-cols-3 2xl:grid-cols-6">
            <x-admin.stat size="lg" label="Students on the board" :value="number_format($board['students'])"
                          :hint="$board['areas'] > 1 ? 'across '.number_format($board['areas']).' areas' : null" />
            <x-admin.stat size="lg" label="Top points" :value="number_format($board['top'])" />
            <x-admin.stat size="lg" label="Average points" :value="number_format($board['average'])" />
            <x-admin.stat size="lg" label="Average accuracy" :value="$board['accuracy'].'%'" />
            <x-admin.stat size="lg" label="Last rebuilt" :value="$when($board['updated_at'], 'Not yet')" :hint="$board['group']" />
            <x-admin.stat size="lg" label="Next rebuild" :value="$when($board['next_update_at'], 'Due now')" />
        </div>
    </section>

    @if ($single && $podium->isNotEmpty())
        <section id="podium" class="grid gap-4 sm:grid-cols-3 scroll-mt-16">
            @foreach ($podium as $entry)
                <a href="{{ route('admin.users.show', $entry->student_id) }}"
                   class="bg-white border rounded shadow-sm p-4 hover:shadow {{ $entry->rank === 1 ? 'border-amber-300 bg-amber-50' : 'border-slate-200' }}">
                    <p class="text-xs font-medium text-slate-500">{{ \App\Support\TopperTitleText::ordinal($entry->rank) }}</p>
                    <p class="mt-1 text-lg font-semibold text-slate-900">{{ $entry->student?->name }}</p>
                    <p class="text-xs text-slate-500">
                        Class {{ $entry->student?->grade?->number }} &middot; {{ $entry->student?->school?->name_en ?? 'no school' }}
                    </p>
                    <p class="mt-2 text-sm text-slate-800">
                        <span class="font-semibold">{{ number_format($entry->points) }}</span> pts
                        &middot; {{ $entry->accuracy }}% accuracy
                    </p>
                </a>
            @endforeach
        </section>

        <x-admin.panel id="top" class="scroll-mt-16" title="Top 20"
                       subtitle="Points of the top twenty places. Hover a bar for the student.">
            <x-admin.bar-chart :bars="$topBars" label="Points of the top twenty" />
        </x-admin.panel>
    @endif

    <x-admin.panel id="board" class="scroll-mt-16" title="Full board"
                   :subtitle="'Places 1 to '.$certificateRank.' hold a certificate.'.(! $single ? ' Each area is ranked on its own - pick an area above to see one board.' : '')"
                   :aside="number_format($entries->total()).' placings'">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    @if (! $single)<th class="px-4 py-2.5 font-medium">Area</th>@endif
                    <th class="px-4 py-2.5 font-medium">Rank</th>
                    <th class="px-4 py-2.5 font-medium">Student</th>
                    <th class="px-4 py-2.5 font-medium">Class</th>
                    @if ($showSchool)<th class="px-4 py-2.5 font-medium">School</th>@endif
                    <th class="px-4 py-2.5 font-medium text-right">Points</th>
                    <th class="px-4 py-2.5 font-medium text-right">Answered</th>
                    <th class="px-4 py-2.5 font-medium text-right">Accuracy</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($entries as $entry)
                    <tr class="hover:bg-slate-50">
                        @if (! $single)
                            <td class="px-4 py-2.5 min-w-40 whitespace-normal">
                                <a href="{{ request()->fullUrlWithQuery(['scope_id' => $entry->scope_id, 'page' => null]) }}" class="text-slate-700 hover:underline">{{ $place($entry) }}</a>
                            </td>
                        @endif
                        <td class="px-4 py-2.5 font-medium whitespace-nowrap">
                            {{ $entry->rank }}
                            @if ($entry->rank <= $certificateRank)
                                <span class="ml-1 rounded bg-violet-100 px-1.5 py-0.5 text-[11px] font-medium text-violet-800" title="Holds a certificate">cert</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5">
                            <a href="{{ route('admin.users.show', $entry->student_id) }}" class="text-slate-800 hover:underline">
                                {{ $entry->student?->name }}
                            </a>
                        </td>
                        <td class="px-4 py-2.5">Class {{ $entry->student?->grade?->number }}</td>
                        @if ($showSchool)<td class="px-4 py-2.5 min-w-48 whitespace-normal">{{ $entry->student?->school?->name_en ?? '—' }}</td>@endif
                        <td class="px-4 py-2.5 text-right">{{ number_format($entry->points) }}</td>
                        <td class="px-4 py-2.5 text-right">{{ number_format($entry->answered) }}</td>
                        <td class="px-4 py-2.5 text-right">{{ $entry->accuracy }}%</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-10 text-center text-slate-500">
                            No board here yet. Boards are rebuilt on the schedule set under System &rarr; Settings &rarr; Leaderboards.
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-admin.panel>

    @if ($entries->hasPages())<div class="mt-4">{{ $entries->links() }}</div>@endif
@endsection
