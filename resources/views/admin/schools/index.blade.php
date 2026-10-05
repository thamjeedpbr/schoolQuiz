@extends('admin.layout')

@section('title', 'Schools')
@section('heading', 'Schools')
@section('subheading', 'The master list students pick from at registration. Picking one is optional for them.')

@section('actions')
    <a href="{{ route('admin.schools.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add school
    </a>
@endsection

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-3">
        <x-admin.field name="search" label="Search name or code" :value="request('search')" />
        <x-admin.field name="district_id" label="District" type="select"
                       :options="$districts" :value="request('district_id')" placeholder="Any district" />
        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.schools.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <p class="text-sm text-slate-500">{{ number_format($records->total()) }} schools</p>

    <x-admin.table
        :records="$records"
        route-name="admin.schools"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'Name' => fn ($r) => $r->name_en,
            'Malayalam' => fn ($r) => $r->name_ml,
            'Sub district' => fn ($r) => $r->subDistrict?->name_en,
            'District' => fn ($r) => $r->district?->name_en,
            'Type' => fn ($r) => trim(($r->category ?? '').' '.($r->management ?? '')),
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
