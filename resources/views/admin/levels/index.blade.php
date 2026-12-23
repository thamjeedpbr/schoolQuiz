@extends('admin.layout')

@section('title', 'Levels')
@section('heading', 'Levels (the journey)')
@section('subheading', 'Students climb on XP: ' . config('quiz.xp.correct') . ' for a right answer, ' . config('quiz.xp.wrong') . ' for a wrong one, less on repeats. Adding questions never moves a level. After the last level here, each further one costs ' . number_format($endlessStep) . ' XP (System → Settings).')

@section('actions')
    @can('manage-records', App\Models\Level::class)
        <a href="{{ route('admin.levels.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add
        </a>
    @endcan
@endsection

@section('content')
    <x-admin.jump-links :links="['summary' => 'Summary', 'students' => 'Students on the journey', 'curve' => 'XP curve', 'levels' => 'All levels']" />

    <section id="summary" class="grid gap-4 grid-cols-2 lg:grid-cols-5 scroll-mt-16">
        <x-admin.stat size="lg" label="Levels" :value="number_format($journey['levels'])" />
        <x-admin.stat size="lg" label="Students" :value="number_format($journey['students'])" />
        <x-admin.stat size="lg" label="Average level" :value="$journey['average']" />
        <x-admin.stat size="lg" label="At or past the last level" :value="number_format($journey['at_top'])" />
        <x-admin.stat size="lg" label="XP to reach the last level" :value="number_format($journey['top_xp'])" />
    </section>

    <section class="grid gap-4 lg:grid-cols-2">
        <x-admin.panel id="students" class="scroll-mt-16" title="Students on the journey"
                       subtitle="How many students stand on each level right now. Hover a bar for the count.">
            <x-admin.bar-chart :bars="$distribution" label="Students per level" />
        </x-admin.panel>

        <x-admin.panel id="curve" class="scroll-mt-16" title="XP curve"
                       subtitle="XP needed to reach each level. A sudden jump is where students stall.">
            <x-admin.bar-chart :bars="$curve" label="XP required per level" />
        </x-admin.panel>
    </section>

    <section id="levels" class="scroll-mt-16">
        <x-admin.table
            :records="$records"
            route-name="admin.levels"
            :model="App\Models\Level::class"
            :columns="[
                'Level' => fn ($r) => $r->level_number,
                'Title' => fn ($r) => $r->translate('title'),
                'XP required' => fn ($r) => number_format($r->xp_required),
                'Step from previous' => function ($r) use ($levelsByNumber) {
                    $below = $levelsByNumber->get($r->level_number - 1);

                    return $below ? '+' . number_format($r->xp_required - $below->xp_required) : '—';
                },
                'Questions pinned' => fn ($r) => number_format($questionCounts[$r->id] ?? 0),
                'Students here' => fn ($r) => number_format($studentsAt->get($r->level_number, 0)),
            ]" />
    </section>
@endsection
