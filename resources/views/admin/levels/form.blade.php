@extends('admin.layout')

@section('title', $record->exists ? 'Edit level' : 'New level')
@section('heading', $record->exists ? 'Edit level' : 'New level')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.levels" label="level">
        <x-admin.field name="level_number" label="Level number" type="number" required :value="$record->level_number" />
        <x-admin.field name="xp_required" label="XP required" type="number" required :value="$record->xp_required" />
        <x-admin.translatable name="title" label="Title" :value="$record->title ?? []" />
    </x-admin.form-shell>
@endsection
