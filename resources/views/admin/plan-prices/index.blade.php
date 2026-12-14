@extends('admin.layout')

@section('title', 'Prices')
@section('heading', 'Prices')
@section('subheading', 'One row per plan per billing cycle. A longer cycle is a separate price, not a multiple.')

@section('actions')
    <a href="{{ route('admin.plan-prices.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add price
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.plan-prices"
        :columns="array_merge([
            'Plan' => fn ($r) => $r->plan?->translate('name') ?? '—',
            'Cycle' => fn ($r) => $r->period->label(),
            'Price' => fn ($r) => App\Http\Resources\PlanResource::rupees($r->amount),
            'Was' => fn ($r) => $r->hasDiscount()
                ? App\Http\Resources\PlanResource::rupees($r->base_amount).' ('.$r->discountPercent().'% off)'
                : '—',
        ], App\Support\AppSettings::extraStudentsEnabled() ? [
            'Extra child' => fn ($r) => App\Http\Resources\PlanResource::rupees($r->extra_student_amount),
        ] : [], [
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ])" />
@endsection
