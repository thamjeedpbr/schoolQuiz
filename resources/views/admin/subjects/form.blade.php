@extends('admin.layout')

@section('title', $record->exists ? 'Edit subject' : 'New subject')
@section('heading', $record->exists ? 'Edit subject' : 'New subject')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.subjects" label="subject" files>
        <x-admin.field name="code" label="Code" required :value="$record->code" help="Short uppercase key, e.g. MATHS." />
        <x-admin.translatable name="name" label="Name" :value="$record->name ?? []" />

        <div>
            <label for="icon_image" class="block text-sm font-medium text-slate-700">Icon</label>
            <p class="mt-0.5 text-xs text-slate-500">
                Optional. A square picture on a transparent background — PNG, WebP or SVG,
                up to 4&nbsp;MB. <strong>Upload it at whatever size you have;</strong> it is
                resized to 256&nbsp;px and compressed automatically, so a 1&nbsp;MB export
                straight off a design tool is fine and does not need shrinking first.
                <br>
                <strong>Leave it empty and nothing breaks:</strong> the app falls back to the
                subject's first letter in a coloured tile, which is a deliberate design rather
                than a placeholder. Upload icons one subject at a time if you like.
            </p>

            @if ($record->exists && $record->iconUrl())
                <div class="mt-2 flex items-center gap-3">
                    <img src="{{ $record->iconUrl() }}" alt=""
                         class="h-16 w-16 rounded border border-slate-200 bg-slate-50 object-contain">
                    <button form="remove-icon" class="text-sm text-rose-600 underline">Remove</button>
                </div>
            @endif

            <input type="file" id="icon_image" name="icon_image" accept="image/*"
                   class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded file:border-0 file:bg-slate-900 file:px-3 file:py-2 file:text-sm file:text-white">

            @error('icon_image')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <x-admin.field name="order" label="Display order" type="number" :value="$record->order" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>

    {{-- Outside the form above: a form cannot be nested inside another form. --}}
    @if ($record->exists && $record->iconUrl())
        <form id="remove-icon" method="POST" action="{{ route('admin.subjects.icon.destroy', $record) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif
@endsection
