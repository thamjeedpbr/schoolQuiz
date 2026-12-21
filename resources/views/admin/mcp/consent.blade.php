@extends('admin.layout')

@section('title', 'Connect an AI assistant')
@section('heading', 'Connect an AI assistant')

@section('content')
    <div class="max-w-xl">
        @if ($ticket === null)
            <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-2">
                <h2 class="font-medium text-slate-900">This sign-in link has expired</h2>
                <p class="text-sm text-slate-600">Start connecting again from your AI assistant.</p>
            </div>
        @elseif (! $allowed)
            <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-2">
                <h2 class="font-medium text-slate-900">You can't connect an assistant</h2>
                <p class="text-sm text-slate-600">{{ $reason }}</p>
            </div>
        @else
            <form method="POST" action="{{ route('admin.mcp.approve') }}"
                  class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
                @csrf
                <input type="hidden" name="request" value="{{ $sealed }}">

                <div>
                    <h2 class="font-medium text-slate-900">
                        <strong>{{ $ticket->displayName() }}</strong> wants to use the admin panel as you
                    </h2>
                    <p class="mt-1 text-sm text-slate-600">
                        Signed in as <strong>{{ auth()->user()->name }}</strong>. It will send you back to
                        <code class="text-xs">{{ $ticket->redirectHost() }}</code>.
                    </p>
                </div>

                <p class="text-sm text-slate-600">
                    It can do only what your role allows here, and every change it makes is recorded under
                    System → AI connectors, where you can disconnect it at any time.
                </p>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium text-slate-700 mb-1">Access</legend>
                    @if ($ticket->wantsWrite)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="radio" name="access" value="write" checked class="mt-1">
                            <span><strong>Read &amp; write</strong> - search the bank, add and edit questions, and
                                (if your role allows) verify and publish them.</span>
                        </label>
                    @endif
                    <label class="flex items-start gap-2 text-sm">
                        <input type="radio" name="access" value="read" @checked(! $ticket->wantsWrite) class="mt-1">
                        <span><strong>Read only</strong> - search and read questions and counts; no changes.</span>
                    </label>
                </fieldset>

                <div class="flex gap-2 pt-1">
                    <button type="submit" class="rounded bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">
                        Allow
                    </button>
                    <button type="submit" formaction="{{ route('admin.mcp.deny') }}"
                            class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                        Deny
                    </button>
                </div>
            </form>
        @endif
    </div>
@endsection
