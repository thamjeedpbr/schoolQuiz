@extends('admin.layout')

@section('title', $record->exists ? 'Edit price' : 'Add price')
@section('heading', $record->exists ? 'Edit price' : 'Add price')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.plan-prices" :label="$label">
        <x-admin.field name="plan_id" label="Plan" type="select" :options="$plans"
                       :value="$record->plan_id" required />

        <x-admin.field name="period" label="Billing cycle" type="select" :options="$periods"
                       :value="$record->period?->value" required />

        {{-- Rupees in, paise stored. Nobody should type trailing zeroes. --}}
        <x-admin.field name="amount_rupees" label="Price (₹)" type="number" step="0.01"
                       :value="$record->exists ? $record->amount / 100 : null" required
                       hint="What the family pays for one cycle." />

        <x-admin.field name="extra_student_rupees" label="Extra child (₹)" type="number" step="0.01"
                       :value="$record->exists ? $record->extra_student_amount / 100 : 0" required
                       hint="Per additional child, for the same cycle." />

        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
