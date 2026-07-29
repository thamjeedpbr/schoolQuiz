@extends('admin.layout')

@section('title', 'Sub districts')
@section('heading', 'Sub districts')
@section('subheading', 'Kerala educational sub-districts, used for sub-district rankings.')

@section('actions')
    <a href="{{ route('admin.sub-districts.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.sub-districts"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'English name' => fn ($r) => $r->name_en,
            'District' => fn ($r) => $r->district?->name_en,
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
