@extends('admin.layout')

@section('title', $record->exists ? 'Edit level' : 'New level')
@section('heading', $record->exists ? 'Edit level' : 'New level')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.levels" label="level">
        <x-admin.field name="level_number" label="Level number" type="number" required :value="$record->level_number" />
        <x-admin.field name="xp_auto" label="Auto: set the XP from the questions pinned to the level below" type="checkbox"
                       :value="$record->xp_auto ?? false"
                       :help="'Reaching this level needs ' . $xpPerQuestion . ' XP for every published, verified question pinned to the level below (the larger of the Malayalam and English counts). It changes as questions are added. While the level below has no questions, the manual XP below is used.'" />
        <x-admin.field name="xp_manual" label="XP required (manual)" type="number" required
                       :value="$record->xp_manual ?? $record->xp_required"
                       :help="$record->exists && $record->xp_required !== $record->xp_manual
                           ? 'Students currently need ' . number_format($record->xp_required) . ' XP for this level: an Auto level below it has moved it.'
                           : null" />
        <x-admin.translatable name="title" label="Title" :value="$record->title ?? []" />
    </x-admin.form-shell>
@endsection
