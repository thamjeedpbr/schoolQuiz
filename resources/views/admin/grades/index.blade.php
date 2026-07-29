@extends('admin.layout')

@section('title', 'Classes')
@section('heading', 'Classes')
@section('subheading', 'Class 1 to 10. A student is served questions from their class and every class below it.')

@section('actions')
    <a href="{{ route('admin.grades.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.grades"
        :columns="[
            'Class' => fn ($r) => $r->number,
            'Name' => fn ($r) => $r->translate('name'),
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
