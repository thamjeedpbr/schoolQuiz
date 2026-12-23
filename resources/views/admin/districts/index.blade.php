@extends('admin.layout')

@section('title', 'Districts')
@section('heading', 'Districts')
@section('subheading', 'District rankings group by this. Counts show how many students each district has brought in.')

@section('actions')
    @can('manage-records', App\Models\District::class)
        <a href="{{ route('admin.districts.create') }}"
           class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Add
        </a>
    @endcan
@endsection

@use('App\Services\Reports\Enrolment')

@php
    // The schools behind a figure: the same window and dates, narrowed to this place.
    $schools = fn ($r, string $figure) => route('admin.schools.index', array_filter([
        'district_id' => $r->id,
        'joined_from' => request('joined_from'),
        'joined_to' => request('joined_to'),
        'active_days' => request('active_days'),
        'students' => $figure === 'paid' ? 'paid' : 'with',
        'order' => $figure,
    ]));
@endphp

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.field name="search" label="Search name or code" :value="request('search')" />
        <x-admin.field name="state_id" label="State" type="select"
                       :options="$states" :value="request('state_id')" placeholder="Any state" />
        @include('admin.partials.enrolment-filters')
        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.districts.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <x-admin.enrolment-summary :totals="$totals" :enrolment="$enrolment" places="districts" />

    <x-admin.table
        :records="$records"
        route-name="admin.districts"
        :model="App\Models\District::class"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'English name' => fn ($r) => $r->name_en,
            'State' => fn ($r) => $r->state?->name_en,
            'Registered' => fn ($r) => Enrolment::cell($r, 'registered', $schools($r, 'registered')),
            'Joined' => fn ($r) => Enrolment::cell($r, 'joined', $schools($r, 'joined')),
            'Paid' => fn ($r) => Enrolment::cell($r, 'paid', $schools($r, 'paid')),
            'Trial' => fn ($r) => Enrolment::cell($r, 'trial', $schools($r, 'trial')),
            'Active' => fn ($r) => Enrolment::cell($r, 'active', $schools($r, 'active')),
            'Listed' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
