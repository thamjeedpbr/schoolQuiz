@extends('admin.layout')

@section('title', $record->exists ? 'Edit subject' : 'New subject')
@section('heading', $record->exists ? 'Edit subject' : 'New subject')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.subjects" label="subject" files>
        <x-admin.field name="code" label="Code" required :value="$record->code" help="Short uppercase key, e.g. MATHS." />
        <x-admin.translatable name="name" required label="Name" :value="$record->name ?? []" />

        <div>
            <label for="icon_image" class="block text-sm font-medium text-slate-700">Icon</label>
            <p class="mt-0.5 text-xs text-slate-500">
                Optional. Square PNG, WebP or SVG on a transparent background, up to 4&nbsp;MB —
                any size, it is resized automatically. Without one, the app shows the subject's
                first letter in a coloured tile.
            </p>

            @if ($record->exists && $record->iconUrl())
                <div class="mt-2 flex items-center gap-3">
                    <img src="{{ $record->iconUrl() }}" alt=""
                         class="h-16 w-16 rounded border border-slate-200 bg-slate-50 object-contain">
                    <button form="remove-icon" class="text-sm text-rose-600 underline">Remove</button>
                </div>
            @endif

            <input type="file" id="icon_image" name="icon_image" accept="image/*"
                   class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-brand-600 file:px-3 file:py-2 file:text-sm file:text-white">

            @error('icon_image')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <x-admin.field name="order" label="Display order" type="number" :value="$record->order" min="0"
                       help="Lowest first. Leave blank to put it last." />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
        <x-admin.field name="in_timed_quiz" label="Show in Timed Quiz" type="checkbox" :value="$record->in_timed_quiz ?? true"
                       help="Off: students cannot pick this subject in the Timed Quiz, and the mixed Timed Quiz leaves its questions out. Everywhere else is unchanged." />
    </x-admin.form-shell>

    {{-- Outside the form above: a form cannot be nested inside another form. --}}
    @if ($record->exists && $record->iconUrl())
        <form id="remove-icon" method="POST" action="{{ route('admin.subjects.icon.destroy', $record) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif
@endsection
