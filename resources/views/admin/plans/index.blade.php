@extends('admin.layout')

@section('title', 'Plans')
@section('heading', 'Plans')
@section('subheading', 'What can be sold. Prices are a separate screen — one plan has three.')

@section('actions')
    <a href="{{ route('admin.plans.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add plan
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.plans"
        :columns="[
            'Code' => fn ($r) => $r->code,
            'Name' => fn ($r) => $r->translate('name'),
            'Exam category' => fn ($r) => $r->examCategory?->code ?? 'Every category',
            'Trial' => fn ($r) => $r->trial_days > 0 ? $r->trial_days.' days' : '—',
            'Prices' => fn ($r) => $r->prices->count() ?: '—',
            'Features' => fn ($r) => count($r->featureList()).' of '.count(\App\Enums\Feature::cases()),
            'Default' => fn ($r) => $r->is_default ? 'Yes' : '',
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
