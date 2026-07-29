@extends('admin.layout')

@section('title', $record->exists ? 'Edit state' : 'New state')
@section('heading', $record->exists ? 'Edit state' : 'New state')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.states" label="state">
        <x-admin.field name="code" label="Code" required :value="$record->code" />
        <x-admin.field name="name_en" label="English name" required :value="$record->name_en" />
        <x-admin.field name="name_ml" label="Malayalam name" :value="$record->name_ml" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
