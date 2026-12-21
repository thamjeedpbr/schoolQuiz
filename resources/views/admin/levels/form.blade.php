@extends('admin.layout')

@section('title', $record->exists ? 'Edit level' : 'New level')
@section('heading', $record->exists ? 'Edit level' : 'New level')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.levels" label="level">
        <x-admin.field name="level_number" label="Level number" type="number" required :value="$record->level_number" />
        <x-admin.field name="points_auto" label="Auto: set the points from the questions pinned to the level below" type="checkbox"
                       :value="$record->points_auto ?? false"
                       :help="'Reaching this level needs ' . $pointsPerQuestion . ' points for every published, verified question pinned to the level below (the larger of the Malayalam and English counts). It changes as questions are added. While the level below has no questions, the manual points below are used.'" />
        <x-admin.field name="points_manual" label="Points required (manual)" type="number" required
                       :value="$record->points_manual ?? $record->points_required"
                       :help="$record->exists && $record->points_required !== $record->points_manual
                           ? 'Students currently need ' . number_format($record->points_required) . ' points for this level: an Auto level below it has moved it.'
                           : null" />
        <x-admin.translatable name="title" label="Title" :value="$record->title ?? []" />
    </x-admin.form-shell>
@endsection
