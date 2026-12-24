@extends('admin.layout')

@section('title', $record->exists ? 'Edit topic' : 'New topic')
@section('heading', $record->exists ? 'Edit topic' : 'New topic')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.topics" label="topic">
        <x-admin.field name="subject_id" label="Subject" type="select" required :options="$subjects" :value="$record->subject_id" />
        <x-admin.field name="grade_id" label="Class" type="select" :options="$grades" :value="$record->grade_id" />
        <x-admin.translatable name="name" required label="Name" :value="$record->name ?? []" />
        <x-admin.field name="order" label="Display order" type="number" :value="$record->order" min="0"
                       help="Lowest first. Leave blank to put it last." />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
