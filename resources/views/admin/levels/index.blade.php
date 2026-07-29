@extends('admin.layout')

@section('title', 'Levels')
@section('heading', 'Levels')
@section('subheading', 'A student level is the highest one whose XP they have reached, so re-costing the curve recalculates everybody.')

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
            'XP required' => fn ($r) => number_format($r->xp_required),
            'Title' => fn ($r) => $r->translate('title'),
        ]" />
@endsection
