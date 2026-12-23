{{-- The form behind <x-admin.icon-image>'s Remove button. --}}
@props(['record', 'action'])

@if ($record->exists && $record->iconUrl())
    <form id="remove-icon" method="POST" action="{{ $action }}">
        @csrf
        @method('DELETE')
    </form>
@endif
