@extends('admin.layout')

@section('title', $record->exists ? 'Edit AI model' : 'Add AI model')
@section('heading', $record->exists ? 'Edit AI model' : 'Add AI model')

@section('actions')
    <a href="{{ route('admin.ai-models.index') }}" class="text-sm text-slate-600 hover:underline">
        &larr; AI models
    </a>
@endsection

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.ai-models" :label="$label">
        <x-admin.field name="name" label="Name" :value="$record->name" required
                       help="What editors pick from the dropdown — “Claude Sonnet”, “Gemini Flash”." />

        <x-admin.field name="provider" label="Provider" type="select" required
                       :options="$providers" :value="$record->provider?->value" />

        {{-- Where to get a key for whichever provider is selected, swapped by
             the script at the bottom. Saves a search for the one page an
             administrator actually needs. --}}
        <p id="provider-hint" class="-mt-3 text-xs text-slate-500"></p>

        <div>
            <label for="model_id" class="block text-sm font-medium text-slate-700">
                Model id <span class="text-rose-500">*</span>
            </label>
            {{-- Free text with suggestions, never a fixed list: providers add and
                 retire ids constantly, and a new model should be usable the day it
                 ships without waiting for a deploy. --}}
            <input type="text" id="model_id" name="model_id" list="model-suggestions" required
                   value="{{ old('model_id', $record->model_id) }}" autocomplete="off"
                   class="mt-1 block w-full rounded border px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400 {{ $errors->has('model_id') ? 'border-rose-400' : 'border-slate-300' }}">
            <datalist id="model-suggestions"></datalist>
            <p class="mt-1 text-xs text-slate-500">
                Exactly as the provider names it. Start typing for suggestions — they are
                hints only, and go out of date; the provider's own model list is the truth.
            </p>
            @error('model_id')
                <p class="mt-1 text-sm text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Write-only: the stored key is never rendered back. --}}
        <div>
            <label for="api_key" class="block text-sm font-medium text-slate-700">
                API key @unless ($record->exists)<span class="text-rose-500">*</span>@endunless
            </label>
            <input type="password" id="api_key" name="api_key" autocomplete="off" value=""
                   placeholder="{{ $record->exists ? 'Leave blank to keep the current key' : '' }}"
                   class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400"
                   @unless ($record->exists) required @endunless>
            <p class="mt-1 text-xs text-slate-500">
                Stored encrypted. It is never shown again — on edit, leaving this blank keeps
                the key already stored.
            </p>
            @error('api_key')
                <p class="mt-1 text-sm text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        <x-admin.field name="is_default" label="Pre-selected on the generate screen" type="checkbox"
                       :value="$record->is_default"
                       help="Exactly one model can hold this — ticking it unticks the others." />

        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>

    @if ($record->exists)
        <form method="POST" action="{{ route('admin.ai-models.test', $record) }}" class="mt-4">
            @csrf
            <button class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                Test connection
            </button>
            <span class="ml-2 text-xs text-slate-500">Sends one tiny prompt on the stored key.</span>
        </form>
    @endif

    {{-- No framework here, same as the rest of the panel: swap the suggestions
         and the "where do I get a key" line when the provider changes. --}}
    <script>
        (() => {
            const meta = @json($providerMeta);
            const provider = document.getElementById('provider');
            const list = document.getElementById('model-suggestions');
            const hint = document.getElementById('provider-hint');

            const refresh = () => {
                const info = meta[provider.value];
                list.innerHTML = '';
                hint.textContent = '';

                if (!info) return;

                for (const id of info.models) {
                    const option = document.createElement('option');
                    option.value = id;
                    list.appendChild(option);
                }

                hint.innerHTML =
                    (info.free ? 'Has a free tier. ' : '') +
                    'Get a key at <a class="text-indigo-600 hover:underline" target="_blank" rel="noopener" href="' +
                    info.key_url + '">' + info.key_url + '</a>';
            };

            provider.addEventListener('change', refresh);
            refresh();
        })();
    </script>
@endsection
