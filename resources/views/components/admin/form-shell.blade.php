{{--
    The create/edit form wrapper: posts to store or update depending on whether the
    record already exists, and supplies CSRF, method spoofing and the buttons.
--}}
@props([
    'record',
    'routeName',
    'label',
])

@php $isEdit = $record->exists; @endphp

<form method="POST"
      action="{{ $isEdit ? route("{$routeName}.update", $record) : route("{$routeName}.store") }}"
      class="max-w-3xl space-y-5">
    @csrf
    @if ($isEdit)
        @method('PUT')
    @endif

    <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
        {{ $slot }}
    </div>

    <div class="flex items-center gap-3">
        <button type="submit"
                class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            {{ $isEdit ? 'Save changes' : "Create {$label}" }}
        </button>
        <a href="{{ route("{$routeName}.index") }}" class="text-sm text-slate-600 hover:text-slate-900 underline">
            Cancel
        </a>
    </div>
</form>
