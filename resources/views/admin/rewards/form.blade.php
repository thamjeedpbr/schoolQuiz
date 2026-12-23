@extends('admin.layout')

@section('title', $record->exists ? 'Edit reward' : 'New reward')
@section('heading', $record->exists ? 'Edit reward' : 'New reward')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.rewards" label="reward" files>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-admin.field name="type" label="Type" type="select" required
                           :options="$types" :value="$record->type?->value" />

            <x-admin.field name="day_index" label="Day of the run" type="number"
                           :value="$record->day_index"
                           help="1 for a new streak. Adding a day lengthens the cycle." />
        </div>

        <x-admin.translatable name="name" label="Name" :value="$record->name ?? []" />

        <x-admin.icon-image :record="$record" help="Without one, the app draws its own." />

        <div class="grid gap-4 sm:grid-cols-2">
            <x-admin.field name="coins" label="Coins granted" type="number" required
                           :value="$record->payload['coins'] ?? 0" />
        </div>

        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>

    <x-admin.icon-image-remove :record="$record" :action="$record->exists ? route('admin.rewards.icon.destroy', $record) : ''" />
@endsection
