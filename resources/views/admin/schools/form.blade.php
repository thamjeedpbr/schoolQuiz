@extends('admin.layout')

@section('title', $record->exists ? 'Edit school' : 'New school')
@section('heading', $record->exists ? 'Edit school' : 'New school')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.schools" label="school">
        <div class="grid gap-4 sm:grid-cols-2">
            <x-admin.field name="code" label="School code" required :value="$record->code" />
            <x-admin.field name="sub_district_id" label="Sub district" type="select"
                           :options="$subDistricts" :value="$record->sub_district_id"
                           help="District and state are filled in from this automatically." />
            <x-admin.field name="name_en" label="English name" required :value="$record->name_en" />
            <x-admin.field name="name_ml" label="Malayalam name" :value="$record->name_ml" />
            <x-admin.field name="category" label="Category" type="select"
                           :options="$categories" :value="$record->category" />
            <x-admin.field name="management" label="Management" type="select"
                           :options="$managements" :value="$record->management" />
            <x-admin.field name="place" label="Place" :value="$record->place" />
            <x-admin.field name="post_office" label="Post office" :value="$record->post_office" />
            <x-admin.field name="pincode" label="Pincode" :value="$record->pincode" />
            <x-admin.field name="medium" label="Medium of instruction" :value="$record->medium" />
            <x-admin.field name="phone" label="Phone" :value="$record->phone" />
            <x-admin.field name="email" label="Email" type="email" :value="$record->email" />
        </div>

        <x-admin.field name="address_line" label="Address" type="textarea" :rows="2" :value="$record->address_line" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
