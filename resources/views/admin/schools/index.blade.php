@extends('admin.layout')

@section('title', 'Schools')
@section('heading', 'Schools')
@section('subheading', 'The master list students pick from at registration, with how many have joined from each school.')

@use('App\Services\Reports\Enrolment')

@section('actions')
    @can('manage-records', App\Models\School::class)
        <a href="{{ route('admin.schools.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add school
        </a>
    @endcan
@endsection

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.field name="search" label="Search name or code" :value="request('search')" />
        <x-admin.field name="state_id" label="State" type="select"
                       :options="$states" :value="request('state_id')" placeholder="Any state" />
        <x-admin.field name="district_id" label="District" type="select"
                       :options="$districts" :value="request('district_id')" placeholder="Any district" />
        <x-admin.field name="sub_district_id" label="Sub district" type="select"
                       :options="$subDistricts" :value="request('sub_district_id')" placeholder="Any sub district" />
        <x-admin.field name="category" label="Category" type="select"
                       :options="$categories" :value="request('category')" placeholder="Any category" />
        <x-admin.field name="management" label="Management" type="select"
                       :options="$managements" :value="request('management')" placeholder="Any management" />
        <x-admin.field name="is_active" label="Listed" type="select"
                       :options="['1' => 'Active only', '0' => 'Inactive only']" :value="request('is_active')" placeholder="Active and inactive" />
        @include('admin.partials.enrolment-filters')
        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.schools.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <x-admin.enrolment-summary :totals="$totals" :enrolment="$enrolment" places="schools" />

    <p class="text-sm text-slate-500">{{ number_format($records->total()) }} schools</p>

    <x-admin.table
        :records="$records"
        route-name="admin.schools"
        :model="App\Models\School::class"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'Name' => fn ($r) => $r->name_en,
            'Sub district' => fn ($r) => $r->subDistrict?->name_en,
            'District' => fn ($r) => $r->district?->name_en,
            'Type' => fn ($r) => trim(($r->category ?? '').' '.($r->management ?? '')),
            'Registered' => fn ($r) => Enrolment::cell($r, 'registered'),
            'Joined' => fn ($r) => Enrolment::cell($r, 'joined'),
            'Paid' => fn ($r) => Enrolment::cell($r, 'paid'),
            'Trial' => fn ($r) => Enrolment::cell($r, 'trial'),
            'Active' => fn ($r) => Enrolment::cell($r, 'active'),
            'Listed' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
