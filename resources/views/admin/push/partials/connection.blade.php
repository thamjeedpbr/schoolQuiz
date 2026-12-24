{{-- The Firebase service account pushes go out through. --}}
<div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0 break-words">
            <h2 class="font-medium text-slate-900">Firebase</h2>
            @if ($connected)
                <p class="mt-1 text-sm text-emerald-700">
                    Connected to <span class="font-mono">{{ $projectId }}</span>
                    as <span class="font-mono">{{ $clientEmail }}</span>.
                </p>
                @unless ($fromPanel)
                    <p class="mt-1 text-xs text-slate-500">From the server's <code>FCM_CREDENTIALS</code>. A key saved here takes its place.</p>
                @endunless
            @else
                <p class="mt-1 text-sm text-slate-500">
                    Not connected. Notifications still reach the in-app inbox; nothing is pushed.
                </p>
            @endif
        </div>
        @if ($connected)
            <div class="flex shrink-0 gap-2">
                <form method="POST" action="{{ route('admin.push.check') }}">
                    @csrf
                    <button type="submit" class="rounded border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                        Test connection
                    </button>
                </form>
                @if ($fromPanel)
                    <form method="POST" action="{{ route('admin.push.credentials.remove') }}"
                          onsubmit="return confirm('Stop every push notification? The in-app inbox carries on.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="rounded border border-rose-300 px-3 py-2 text-sm text-rose-700 hover:bg-rose-50">
                            Disconnect
                        </button>
                    </form>
                @endif
            </div>
        @endif
    </div>

    <p class="text-sm text-slate-600">
        Registered devices:
        @foreach (['android' => 'Android', 'web' => 'Web', 'ios' => 'iOS'] as $platform => $label)
            <span class="ml-2">{{ $label }} <strong>{{ number_format($deviceCounts[$platform] ?? 0) }}</strong>@unless (in_array($platform, $platforms, true)) <span class="text-xs text-slate-400">(not sent to yet)</span>@endunless</span>
        @endforeach
    </p>

    <details @if (! $connected || $errors->has('credentials_json')) open @endif class="border-t border-slate-100 pt-4">
        <summary class="cursor-pointer text-sm font-medium text-slate-700">
            {{ $connected ? 'Replace the service-account key' : 'Connect Firebase' }}
        </summary>
        <form method="POST" action="{{ route('admin.push.credentials.save') }}" enctype="multipart/form-data" class="mt-3 space-y-3">
            @csrf
            @method('PUT')
            <p class="text-xs text-slate-500">
                Firebase console → Project settings → Service accounts → <em>Generate new private key</em>.
                Upload the file it downloads, or paste its contents. It is stored encrypted and never shown again.
            </p>
            <div>
                <label for="credentials_file" class="block text-sm font-medium text-slate-700">Key file (.json)</label>
                <input type="file" id="credentials_file" name="credentials_file" accept="application/json,.json"
                       class="mt-1 block text-sm text-slate-700">
            </div>
            <x-admin.field name="credentials_json" type="textarea" label="…or paste it" :rows="4" />
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                Save and test
            </button>
        </form>
    </details>

    <p class="text-xs text-slate-500">
        While connected, badges, level-ups and help-desk replies are pushed too. Sending needs the queue worker
        (<code>php artisan queue:work</code>).
    </p>
</div>
