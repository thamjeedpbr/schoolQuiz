@extends('admin.layout')

@section('title', 'Levels')
@section('heading', 'Levels (the journey)')
@section('subheading', 'A student\'s level is the highest one whose points they have reached, so re-costing the curve recalculates everybody. An Auto level needs ' . $pointsPerQuestion . ' points for every question pinned to the level below it.')

@section('actions')
    <a href="{{ route('admin.levels.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add
    </a>
@endsection

@section('content')
    <x-admin.jump-links :links="['summary' => 'Summary', 'students' => 'Students on the journey', 'curve' => 'Points curve', 'levels' => 'All levels']" />

    <section id="summary" class="grid gap-4 grid-cols-2 lg:grid-cols-5 scroll-mt-16">
        <x-admin.stat size="lg" label="Levels" :value="number_format($journey['levels'])" />
        <x-admin.stat size="lg" label="Students" :value="number_format($journey['students'])" />
        <x-admin.stat size="lg" label="Average level" :value="$journey['average']" />
        <x-admin.stat size="lg" label="At the top level" :value="number_format($journey['at_top'])" />
        <x-admin.stat size="lg" label="Points to reach the top" :value="number_format($journey['top_points'])" />
    </section>

    <section class="grid gap-4 lg:grid-cols-2">
        <x-admin.panel id="students" class="scroll-mt-16" title="Students on the journey"
                       subtitle="How many students stand on each level right now. Hover a bar for the count.">
            <x-admin.bar-chart :bars="$distribution" label="Students per level" />
        </x-admin.panel>

        <x-admin.panel id="curve" class="scroll-mt-16" title="Points curve"
                       subtitle="Points needed to reach each level. A sudden jump is where students stall.">
            <x-admin.bar-chart :bars="$curve" label="Points required per level" />
        </x-admin.panel>
    </section>

    <section id="levels" class="scroll-mt-16">
        <x-admin.table
            :records="$records"
            route-name="admin.levels"
            :columns="[
                'Level' => fn ($r) => $r->level_number,
                'Title' => fn ($r) => $r->translate('title'),
                'Points required' => fn ($r) => number_format($r->points_required),
                'Step from previous' => function ($r) use ($levelsByNumber) {
                    $below = $levelsByNumber->get($r->level_number - 1);

                    return $below ? '+' . number_format($r->points_required - $below->points_required) : '—';
                },
                'Mode' => function ($r) use ($levelsByNumber, $questionCounts) {
                    if (! $r->points_auto) {
                        return 'Manual';
                    }
                    $below = $levelsByNumber->get($r->level_number - 1);
                    $count = $below ? ($questionCounts[$below->id] ?? 0) : 0;

                    return $count > 0
                        ? 'Auto - ' . number_format($count) . ' questions below'
                        : 'Auto - no questions below, using manual';
                },
                'Manual points' => fn ($r) => number_format($r->points_manual),
                'Questions pinned' => fn ($r) => number_format($questionCounts[$r->id] ?? 0),
                'Students here' => fn ($r) => number_format($studentsAt->get($r->level_number, 0)),
            ]" />
    </section>
@endsection
