@extends('admin.layout')

@section('title', 'Subjects')
@section('heading', 'Subjects')
@section('subheading', 'The subjects of this exam category. One subject spans every class in it.')

@section('actions')
    @can('manage-records', App\Models\Subject::class)
        <a href="{{ route('admin.subjects.create') }}"
           class="btn btn-primary">
            Add subject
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
