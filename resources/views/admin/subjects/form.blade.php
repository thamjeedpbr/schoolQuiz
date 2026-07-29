@extends('admin.layout')

@section('title', $record->exists ? 'Edit subject' : 'New subject')
@section('heading', $record->exists ? 'Edit subject' : 'New subject')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.subjects" label="subject">
        <x-admin.field name="code" label="Code" required :value="$record->code" help="Short uppercase key, e.g. MATHS." />
        <x-admin.translatable name="name" label="Name" :value="$record->name ?? []" />
        <x-admin.field name="order" label="Display order" type="number" :value="$record->order" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
