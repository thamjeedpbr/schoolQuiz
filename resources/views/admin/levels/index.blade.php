@extends('admin.layout')

@section('title', 'Levels')
@section('heading', 'Levels')
@section('subheading', 'A student level is the highest one whose points they have reached, so re-costing the curve recalculates everybody. An Auto level needs ' . $pointsPerQuestion . ' points for every question pinned to the level below it.')

@section('actions')
    <a href="{{ route('admin.levels.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.levels"
        :columns="[
            'Level' => fn ($r) => $r->level_number,
            'Points required' => fn ($r) => number_format($r->points_required),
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
            'Title' => fn ($r) => $r->translate('title'),
        ]" />
@endsection
