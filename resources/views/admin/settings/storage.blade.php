@extends('admin.layout')

@section('title', $record->exists ? 'Edit storage' : 'Add storage')
@section('heading', $record->exists ? 'Edit storage: '.$record->name : 'Add storage')
@section('subheading', 'A cloud bucket uploads can be kept in. It is tested when you save.')

@section('actions')
    <a href="{{ route('admin.settings.index') }}#storage" class="text-sm text-slate-600 hover:underline">&larr; Settings</a>
@endsection

@section('content')
    @if ($files > 0)
        <p class="max-w-3xl text-sm text-amber-700 bg-amber-50 border border-amber-200 rounded p-2">
            {{ number_format($files) }} {{ Str::plural('upload', $files) }} kept here. The name, keys and public address can
            change; the bucket cannot.
        </p>
    @endif

    <x-admin.form-shell :record="$record" route-name="admin.settings.storage" label="storage">
        <x-admin.field name="name" label="Name" :value="$record->name" required
                       help="How it appears in Settings, e.g. “R2 pictures”." />

        <x-admin.field name="provider" label="Provider" type="select" required
                       :options="$providers" :value="$record->provider?->value ?? 'r2'" />

        <x-admin.field name="bucket" label="Bucket" :value="$record->bucket" required />

        <div>
            <x-admin.field name="region" label="Region" :value="$record->region ?? 'auto'" required />
            <p class="mt-1 text-xs text-slate-500">For example: <span data-hint="region"></span></p>
        </div>

        <div>
            <x-admin.field name="endpoint" label="Endpoint" :value="$record->endpoint" />
            <p class="mt-1 text-xs text-slate-500">For example: <span data-hint="endpoint"></span></p>
        </div>

        <div>
            <x-admin.field name="public_url" label="Public address" :value="$record->public_url"
                           help="Needed for pictures: the address the bucket's files open at. Leave it empty for a private bucket, which can only hold help desk screenshots." />
            <p class="mt-1 text-xs text-slate-500">For example: <span data-hint="public_url"></span></p>
        </div>

        <x-admin.field name="folder" label="Folder" :value="$record->folder"
                       help="Optional. Keeps this site's files apart if the bucket holds other things too." />

        {{-- Write-only: the stored keys are never rendered back. --}}
        @foreach (['access_key' => 'Access key', 'secret_key' => 'Secret key'] as $name => $keyLabel)
            <div>
                <label for="{{ $name }}" class="block text-sm font-medium text-slate-700">
                    {{ $keyLabel }} @unless ($record->exists)<span class="text-rose-500">*</span>@endunless
                </label>
                <input type="password" id="{{ $name }}" name="{{ $name }}" autocomplete="new-password" value=""
                       placeholder="{{ $record->exists ? 'Leave blank to keep the current one' : '' }}"
                       class="mt-1 block w-full rounded border {{ $errors->has($name) ? 'border-rose-400' : 'border-slate-300' }} px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
                @error($name)
                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </div>
        @endforeach
        <p class="text-xs text-slate-500">Stored encrypted and never shown again. <span data-hint="keys"></span></p>
    </x-admin.form-shell>

    @if ($record->exists)
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <form method="POST" action="{{ route('admin.settings.storage.test', $record) }}">
                @csrf
                <button class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                    Test again
                </button>
            </form>
            <form method="POST" action="{{ route('admin.settings.storage.destroy', $record) }}"
                  onsubmit="return confirm('Remove this storage connection?')">
                @csrf
                @method('DELETE')
                <button class="rounded border border-rose-300 bg-white px-4 py-2 text-sm font-medium text-rose-700 hover:bg-rose-50">
                    Remove
                </button>
            </form>
        </div>
    @endif

    <script>
        (() => {
            const hints = @json($hints);
            const provider = document.getElementById('provider');
            const refresh = () => {
                document.querySelectorAll('[data-hint]').forEach((el) => {
                    el.textContent = hints[provider.value]?.[el.dataset.hint] ?? '';
                });
            };
            provider.addEventListener('change', refresh);
            refresh();
        })();
    </script>
@endsection
