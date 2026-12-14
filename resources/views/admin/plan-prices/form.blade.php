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

        {{-- The struck-through figure. Leave blank when nothing is on offer. --}}
        <x-admin.field name="base_amount_rupees" label="Was (₹)" type="number" step="0.01"
                       :value="$record->base_amount ? $record->base_amount / 100 : null"
                       hint="Optional. Shown crossed out beside the price. Must be higher than the price — a discount that is not one is a lie." />

        {{-- Only while extra children are on under System -> Settings. --}}
        @if ($extraStudentsEnabled)
        <x-admin.field name="extra_student_rupees" label="Extra child (₹)" type="number" step="0.01"
                       :value="$record->exists ? $record->extra_student_amount / 100 : 0" required
                       hint="Per additional child, for the same cycle." />

        <x-admin.field name="base_extra_student_rupees" label="Extra child was (₹)" type="number" step="0.01"
                       :value="$record->base_extra_student_amount ? $record->base_extra_student_amount / 100 : null"
                       hint="Optional." />
        @endif

        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
