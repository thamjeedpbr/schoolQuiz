@extends('admin.layout')

@section('title', 'AI connectors')
@section('heading', 'AI connectors')
@section('subheading', 'Use the admin panel from Claude or ChatGPT: search the question bank, add and edit questions, verify and publish them - by chatting. An assistant acts as you and can do only what your role allows.')

@php
    $card = 'bg-white border border-slate-200 rounded shadow-sm p-5';
    $pill = fn (string $status) => match ($status) {
        'active' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'expired' => 'bg-amber-50 text-amber-800 border-amber-200',
        default => 'bg-slate-50 text-slate-600 border-slate-200',
    };
@endphp

@section('content')
    @if (session('error'))
        <div class="rounded border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800">{{ session('error') }}</div>
    @endif

    <div class="max-w-4xl space-y-5">
        @unless ($enabled)
            <div class="rounded border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
                AI connectors are switched off on this server (<code>MCP_ENABLED=false</code>).
            </div>
        @endunless

        @if ($newToken)
            <div class="{{ $card }} border-emerald-300 space-y-2">
                <h2 class="font-medium text-slate-900">Your new token</h2>
                <p class="text-sm text-slate-600">Copy it now - it is not stored and will not be shown again.</p>
                <input type="text" readonly value="{{ $newToken }}" onclick="this.select()"
                       class="w-full rounded border-slate-300 font-mono text-sm">
                <p class="text-xs text-slate-500">Claude Code:</p>
                <pre class="text-xs bg-slate-900 text-slate-100 rounded p-3 overflow-x-auto">claude mcp add --transport http school-quiz {{ $mcpUrl }} --header "Authorization: Bearer {{ $newToken }}"</pre>
            </div>
        @endif

        <div class="{{ $card }} space-y-3">
            <h2 class="font-medium text-slate-900">Connect</h2>
            <p class="text-sm text-slate-600">Server URL:</p>
            <input type="text" readonly value="{{ $mcpUrl }}" onclick="this.select()"
                   class="w-full rounded border-slate-300 font-mono text-sm">
            <ul class="text-sm text-slate-600 list-disc pl-5 space-y-1">
                <li><strong>Claude</strong> (claude.ai / desktop): Settings → Connectors → <em>Add custom connector</em>, paste the URL, then sign in here and choose Allow.</li>
                <li><strong>ChatGPT</strong>: Settings → Apps &amp; Connectors → Advanced → turn on <em>Developer mode</em>, then <em>Create</em>, paste the URL, choose OAuth, and sign in here.</li>
                <li><strong>Claude Code, scripts and other tools</strong> without sign-in: create a personal token below.</li>
            </ul>
        </div>

        <div class="{{ $card }} space-y-3">
            <h2 class="font-medium text-slate-900">Connected assistants{{ $seesEveryone ? ' (everyone)' : '' }}</h2>
            @if ($connections->isEmpty())
                <p class="text-sm text-slate-500">Nothing connected yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-left text-slate-500">
                            <tr>
                                <th class="py-1 pr-3 font-normal">Assistant</th>
                                @if ($seesEveryone)<th class="py-1 pr-3 font-normal">User</th>@endif
                                <th class="py-1 pr-3 font-normal">Access</th>
                                <th class="py-1 pr-3 font-normal">Status</th>
                                <th class="py-1 pr-3 font-normal">Last used</th>
                                <th class="py-1 pr-3 font-normal">Calls</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($connections as $connection)
                                @php $status = $connection->status(); @endphp
                                <tr>
                                    <td class="py-2 pr-3">
                                        {{ $connection->name }}
                                        <span class="block text-xs text-slate-500">
                                            {{ $connection->type === 'token' ? 'Personal token' : 'Signed in' }} · <code>{{ $connection->token_prefix }}…</code>
                                        </span>
                                    </td>
                                    @if ($seesEveryone)<td class="py-2 pr-3">{{ $connection->user?->name }}</td>@endif
                                    <td class="py-2 pr-3">{{ $connection->access === 'write' ? 'Read & write' : 'Read only' }}</td>
                                    <td class="py-2 pr-3">
                                        <span class="inline-flex rounded border px-2 py-0.5 text-xs {{ $pill($status) }}">{{ ucfirst($status) }}</span>
                                        @if ($connection->expiresAt())
                                            <span class="block text-xs text-slate-500">until {{ $connection->expiresAt()->toDateString() }}</span>
                                        @endif
                                    </td>
                                    <td class="py-2 pr-3">{{ $connection->last_used_at?->diffForHumans() ?? 'never' }}</td>
                                    <td class="py-2 pr-3">{{ $connection->calls_count }}</td>
                                    <td class="py-2 text-right">
                                        <form method="POST" action="{{ route('admin.mcp.destroy', $connection) }}"
                                              onsubmit="return confirm('Disconnect {{ e($connection->name) }}?')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="text-red-700 hover:underline">Disconnect</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <form method="POST" action="{{ route('admin.mcp.tokens.store') }}" class="{{ $card }} space-y-3">
            @csrf
            <h2 class="font-medium text-slate-900">Create a personal token</h2>
            <p class="text-sm text-slate-600">For Claude Code and other tools that cannot sign in. Treat it like a password.</p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <label class="text-sm">Name
                    <input type="text" name="name" value="{{ old('name', 'Claude Code') }}" required maxlength="100"
                           class="mt-1 w-full rounded border-slate-300">
                </label>
                <label class="text-sm">Access
                    <select name="access" class="mt-1 w-full rounded border-slate-300">
                        <option value="write">Read &amp; write</option>
                        <option value="read">Read only</option>
                    </select>
                </label>
                <label class="text-sm">Expires after
                    <select name="days" class="mt-1 w-full rounded border-slate-300">
                        @foreach ($tokenDays as $days)
                            <option value="{{ $days }}" @selected($days === 90)>{{ $days }} days</option>
                        @endforeach
                    </select>
                </label>
            </div>
            @error('name')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900">Create token</button>
        </form>

        <div class="{{ $card }} space-y-3">
            <h2 class="font-medium text-slate-900">Recent activity</h2>
            @if ($activity->isEmpty())
                <p class="text-sm text-slate-500">No tool calls yet.</p>
            @else
                <ul class="divide-y divide-slate-100 text-sm">
                    @foreach ($activity as $call)
                        <li class="py-1.5 flex flex-wrap gap-x-3">
                            <span class="text-slate-500 w-36 shrink-0">{{ $call->created_at->format('d M, H:i') }}</span>
                            <span class="w-40 shrink-0">{{ $call->connection?->name }}@if ($seesEveryone) <span class="text-slate-500">· {{ $call->connection?->user?->name }}</span>@endif</span>
                            <code class="shrink-0">{{ $call->tool }}</code>
                            <span class="{{ $call->is_error ? 'text-red-700' : 'text-slate-600' }}">{{ $call->is_error ? $call->error : $call->summary }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
@endsection
