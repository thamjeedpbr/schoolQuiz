@extends('admin.layout')

@section('title', 'States')
@section('heading', 'States')
@section('subheading', 'Top of the geography chain that schools hang from.')

@section('actions')
    <a href="{{ route('admin.states.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.states"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'English name' => fn ($r) => $r->name_en,
            'Malayalam name' => fn ($r) => $r->name_ml,
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
