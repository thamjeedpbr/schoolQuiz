@extends('admin.layout')

@section('title', 'Subjects')
@section('heading', 'Subjects')
@section('subheading', 'Subjects are global: the same subject spans every class that offers it.')

@section('actions')
    @can('manage-records', App\Models\Subject::class)
        <a href="{{ route('admin.subjects.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add
        </a>
    @endcan
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.subjects"
        :model="App\Models\Subject::class"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'Name' => fn ($r) => $r->translate('name'),
            'Order' => fn ($r) => $r->order,
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
