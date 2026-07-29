@extends('admin.layout')

@section('title', 'Districts')
@section('heading', 'Districts')
@section('subheading', 'District rankings group by this.')

@section('actions')
    <a href="{{ route('admin.districts.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.districts"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'English name' => fn ($r) => $r->name_en,
            'Malayalam name' => fn ($r) => $r->name_ml,
            'State' => fn ($r) => $r->state?->name_en,
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
