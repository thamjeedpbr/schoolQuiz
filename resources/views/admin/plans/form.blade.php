@extends('admin.layout')

@section('title', $record->exists ? 'Edit plan' : 'Add plan')
@section('heading', $record->exists ? 'Edit plan' : 'Add plan')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.plans" :label="$label">
        <x-admin.field name="code" label="Code" :value="$record->code" required
                       hint="Short and stable — FAMILY, SCHOOL. Never shown to a parent." />

        <x-admin.translatable name="name" label="Name" :record="$record" required />
        <x-admin.translatable name="description" label="Description" :record="$record" type="textarea"
                              hint="The line under the price on the pricing card." />

        <x-admin.field name="included_students" label="Children included" type="number"
                       :value="$record->included_students ?? 2" required
                       hint="A family with more than this buys extra slots." />

        <x-admin.field name="trial_days" label="Trial days" type="number"
                       :value="$record->trial_days ?? 0"
                       hint="Only the trial plan needs this. 0 for anything sold." />

        <x-admin.field name="includes_premium" label="Includes premium questions" type="checkbox"
                       :value="$record->includes_premium" />

        <x-admin.field name="is_default" label="New accounts start here" type="checkbox"
                       :value="$record->is_default"
                       hint="Exactly one plan can hold this — ticking it unticks the others." />

        <x-admin.field name="order" label="Order" type="number" :value="$record->order ?? 0" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
