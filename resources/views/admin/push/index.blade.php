@extends('admin.layout')

@section('title', 'Push notifications')
@section('heading', 'Push notifications')
@section('subheading', 'Send announcements to families’ Android phones and browsers, through Firebase Cloud Messaging.')

@section('content')
    <div class="max-w-3xl space-y-5">

        {{-- Connection --}}
        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <div class="flex items-start justify-between gap-4">
                <div>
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

        {{-- Compose --}}
        <form method="POST" action="{{ route('admin.push.send') }}"
              class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4"
              onsubmit="return confirm('Send this notification now? It cannot be called back.')">
            @csrf
            <h2 class="font-medium text-slate-900">Send a notification</h2>
            <p class="text-sm text-slate-500">
                Write it in one language or both. Each phone gets the language its app is set to, and the other one
                when that is left blank. It also appears in the app's notification inbox.
            </p>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="title_en" label="Title (English)" help="Up to {{ $titleMax }} characters." />
                <x-admin.field name="title_ml" label="Title (Malayalam)" />
                <x-admin.field name="body_en" type="textarea" :rows="3" label="Message (English)" help="Up to {{ $bodyMax }} characters." />
                <x-admin.field name="body_ml" type="textarea" :rows="3" label="Message (Malayalam)" />
            </div>

            <fieldset class="space-y-3 border-t border-slate-100 pt-4">
                <legend class="text-sm font-medium text-slate-700">Send to</legend>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="radio" name="audience" value="everyone" @checked(old('audience', 'everyone') === 'everyone')>
                    Families - every account with a child, narrowed by class and medium if chosen
                </label>
                <div class="grid gap-4 pl-6 sm:grid-cols-2">
                    <x-admin.field name="grade_id" type="select" label="Class" :options="$grades" placeholder="Every class" />
                    <x-admin.field name="medium" type="select" label="Medium" :options="$mediums" placeholder="Both mediums" />
                </div>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="radio" name="audience" value="account" @checked(old('audience') === 'account')>
                    One account - useful for a test on your own phone first
                </label>
                <div class="pl-6">
                    <x-admin.field name="account" label="Email or phone number" />
                </div>
                @error('audience')
                    <p class="text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </fieldset>

            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                Send
            </button>
        </form>

        {{-- History --}}
        <div class="bg-white border border-slate-200 rounded shadow-sm">
            <h2 class="px-5 pt-5 font-medium text-slate-900">Sent</h2>
            @if ($broadcasts->isEmpty())
                <p class="px-5 py-4 text-sm text-slate-500">Nothing sent yet.</p>
            @else
                <table class="mt-3 w-full text-sm">
                    <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-2">Notification</th>
                            <th class="px-3 py-2">To</th>
                            <th class="px-3 py-2 text-right">Accounts</th>
                            <th class="px-3 py-2 text-right">Pushed</th>
                            <th class="px-5 py-2">When</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($broadcasts as $broadcast)
                            <tr class="align-top">
                                <td class="px-5 py-3">
                                    <div class="font-medium text-slate-900">{{ $broadcast->title['en'] ?? $broadcast->title['ml'] ?? '' }}</div>
                                    <div class="text-slate-500">{{ \Illuminate\Support\Str::limit($broadcast->body['en'] ?? $broadcast->body['ml'] ?? '', 90) }}</div>
                                </td>
                                <td class="px-3 py-3 text-slate-700">{{ $broadcast->audienceLabel() }}</td>
                                <td class="px-3 py-3 text-right">
                                    @if ($broadcast->status === \App\Models\PushBroadcast::SENT)
                                        {{ number_format($broadcast->accounts) }}
                                    @else
                                        <span class="text-amber-600">{{ $broadcast->status === 'queued' ? 'Queued' : 'Sending' }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right" title="Devices: {{ $broadcast->devices }} - delivered {{ $broadcast->delivered }}, failed {{ $broadcast->failed }}">
                                    {{ number_format($broadcast->delivered) }} / {{ number_format($broadcast->devices) }}
                                    @if ($broadcast->failed > 0)
                                        <div class="text-xs text-rose-600">{{ number_format($broadcast->failed) }} failed</div>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-slate-500">
                                    {{ $broadcast->created_at?->format('j M, g:i a') }}
                                    <div class="text-xs">{{ $broadcast->sender?->name }}</div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@endsection
