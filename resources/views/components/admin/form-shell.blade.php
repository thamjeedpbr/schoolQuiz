{{--
    The create/edit form wrapper: posts to store or update depending on whether the
    record already exists, and supplies CSRF, method spoofing and the buttons.

    data-guard: the layout warns before unsaved changes are lost.
--}}
@props([
    'record',
    'routeName',
    'label',
    // Set on any form carrying a file input - without it the upload never arrives.
    'files' => false,
])

@php $isEdit = $record->exists; @endphp

<form method="POST" data-guard
      action="{{ $isEdit ? route("{$routeName}.update", $record) : route("{$routeName}.store") }}"
      @if ($files) enctype="multipart/form-data" @endif
      class="max-w-3xl">
    @csrf
    @if ($isEdit)
        @method('PUT')
    @endif

    <div class="card p-5 space-y-5 sm:p-6">
        {{ $slot }}
    </div>

    {{-- Stays in view, so a long form is saved from wherever you are in it. --}}
    <div class="sticky bottom-0 z-10 -mx-1 mt-2 flex items-center gap-2 bg-slate-100/95 px-1 py-3 backdrop-blur-sm">
        <button type="submit" class="btn btn-primary">
            {{ $isEdit ? 'Save changes' : 'Create '.lcfirst($label) }}
        </button>
        <a href="{{ route("{$routeName}.index") }}" class="btn btn-secondary">Cancel</a>
        <span data-unsaved hidden class="text-xs text-amber-700">Unsaved changes</span>
    </div>
</form>
