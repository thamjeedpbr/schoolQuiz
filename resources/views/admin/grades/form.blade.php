@extends('admin.layout')

@section('title', $record->exists ? 'Edit class' : 'New class')
@section('heading', $record->exists ? 'Edit class' : 'New class')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.grades" label="class">
        <x-admin.field name="number" label="Class number" type="number" required :value="$record->number" />
        <x-admin.translatable name="name" required label="Name" :value="$record->name ?? []" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
