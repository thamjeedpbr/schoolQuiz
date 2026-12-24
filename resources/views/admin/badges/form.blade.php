@extends('admin.layout')

@section('title', $record->exists ? 'Edit badge' : 'New badge')
@section('heading', $record->exists ? 'Edit badge' : 'New badge')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.badges" label="badge" files>
        <x-admin.field name="code" label="Code" required :value="$record->code"
                       help="Short uppercase key, e.g. SUPER_HERO." />

        <x-admin.field name="icon" label="Emoji" :value="$record->icon"
                       help="One emoji, e.g. 🏎️. Shown when there is no image below, and always in older versions of the app." />

        <x-admin.icon-image :record="$record" help="Shown instead of the emoji." />

        <x-admin.translatable name="name" required label="Name" :value="$record->name ?? []" />
        <x-admin.translatable name="description" label="Description" :value="$record->description ?? []" />

        <div class="grid gap-4 sm:grid-cols-3">
            <x-admin.field name="criteria_type" label="Requirement" type="select" required
                           :options="$criteriaTypes" :value="$record->criteria['type'] ?? null" />

            <x-admin.field name="criteria_value" label="Target number" type="number" required
                           :value="$record->criteria['value'] ?? null"
                           help="The number the student has to reach." />

            <x-admin.field name="criteria_subject_code" label="Subject" type="select"
                           :options="$subjectCodes" :value="$record->criteria['subject_code'] ?? null"
                           help="Only used by the mastery requirement." />
        </div>

        <x-admin.field name="criteria_after_level" label="Only after finishing level" type="number"
                       :value="$record->criteria['after_level'] ?? null"
                       help="Optional. 15 means the badge stays locked until the student finishes level 15, whatever their score." />

        <x-admin.field name="order" label="Display order" type="number" :value="$record->order" min="0"
                       help="Lowest first. Leave blank to put it last." />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>

    <x-admin.icon-image-remove :record="$record" :action="$record->exists ? route('admin.badges.icon.destroy', $record) : ''" />
@endsection
