@extends('admin.layout')

@section('title', $record->exists ? 'Edit exam category' : 'New exam category')
@section('heading', $record->exists ? 'Edit exam category' : 'New exam category')
@section('subheading', 'Tick the classes that belong to this exam — that is the whole rule.')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.exam-categories" label="exam category">
        <x-admin.field name="code" label="Code" required :value="$record->code"
                       help="Short uppercase key, e.g. LSS." />

        <x-admin.translatable name="name" label="Name" :value="$record->name ?? []" />

        <x-admin.field name="short_name" label="Short name" :value="$record->short_name" />

        <x-admin.translatable name="description" label="Description" :value="$record->description ?? []" />

        <div>
            <span class="block text-sm font-medium text-slate-700">Classes in this category</span>
            <p class="text-xs text-slate-500">
                A student in any of these classes competes on this exam's leaderboards.
            </p>

            @php $selected = old('grades', $record->exists ? $record->grades->pluck('id')->all() : []); @endphp

            <div class="mt-2 grid grid-cols-2 sm:grid-cols-5 gap-2">
                @foreach ($grades as $id => $label)
                    <label class="flex items-center gap-2 rounded border border-slate-200 px-3 py-2 text-sm">
                        <input type="checkbox" name="grades[]" value="{{ $id }}"
                               @checked(in_array($id, $selected))
                               class="rounded border-slate-300 text-slate-800 focus:ring-slate-400">
                        {{ $label }}
                    </label>
                @endforeach
            </div>

            @error('grades')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <x-admin.field name="order" label="Priority order" type="number" :value="$record->order"
                       help="Lowest wins when a class belongs to more than one category." />

        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true"
                       help="Whether the category can be used at all - questions can still be tagged and it can still be derived for a student while this is off." />

        <x-admin.field name="in_timed_quiz" label="Show in Timed Quiz" type="checkbox" :value="$record->in_timed_quiz ?? true"
                       help="Whether students can pick this category when they start a Timed Quiz." />

        <x-admin.field name="is_published" label="Published" type="checkbox" :value="$record->is_published ?? false"
                       help="Shown as available on the registration form. Unpublished categories still show as a card, marked 'Coming soon', and cannot be selected." />
    </x-admin.form-shell>
@endsection
