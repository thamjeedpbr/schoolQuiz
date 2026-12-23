@extends('admin.layout')

@section('title', 'Badges')
@section('heading', 'Badges')
@section('subheading', 'Achievements. Adding one is a row here, not a code change.')

@section('actions')
    @can('manage-records', App\Models\Badge::class)
        <a href="{{ route('admin.badges.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add badge
        </a>
    @endcan
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.badges"
        :model="App\Models\Badge::class"
        :columns="[
            'Picture' => fn ($r) => view('admin.badges._picture', ['badge' => $r]),
            'Code' => fn ($r) => $r->code,
            'Name' => fn ($r) => $r->translate('name'),
            'Requirement' => fn ($r) => (App\Http\Controllers\Admin\BadgeController::CRITERIA_TYPES[$r->criteria['type'] ?? ''] ?? $r->criteria['type'] ?? '—').': '.($r->criteria['value'] ?? '—'),
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
