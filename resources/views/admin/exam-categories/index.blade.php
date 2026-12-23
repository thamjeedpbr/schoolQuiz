@extends('admin.layout')

@section('title', 'Exam categories')
@section('heading', 'Exam categories')
@section('subheading', 'LSS, USS, NMMS and anything you add. The ticked classes ARE the rule.')

@section('actions')
    @can('manage-records', App\Models\ExamCategory::class)
        <a href="{{ route('admin.exam-categories.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add category
        </a>
    @endcan
@endsection

@section('content')
    <div class="rounded border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900">
        A student's category is worked out from their class, so a student who moves
        from class 4 to class 5 moves from LSS to USS on their own. Where a class is
        ticked against more than one category, the lowest order wins.
    </div>

    <x-admin.table
        :records="$records"
        route-name="admin.exam-categories"
        :model="App\Models\ExamCategory::class"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'Name' => fn ($r) => $r->translate('name'),
            'Classes' => fn ($r) => $r->grades->sortBy('number')->pluck('number')->implode(', ') ?: '— none —',
            'Order' => fn ($r) => $r->order,
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
            'Published' => fn ($r) => $r->is_published ? 'Yes' : 'No',
        ]" />
@endsection
