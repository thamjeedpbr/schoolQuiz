@extends('admin.layout')

@section('title', 'WhatsApp')
@section('heading', 'WhatsApp')
@section('subheading', 'Connect our WhatsApp Business number through QuikPair. It then sends every message, and receives the "Verify with WhatsApp" messages.')

@php
    $badge = fn (bool $ok) => $ok
        ? 'inline-flex rounded bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 border border-emerald-200'
        : 'inline-flex rounded bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 border border-amber-200';
@endphp

@section('content')
    @if (session('error'))
        <div class="rounded border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800">{{ session('error') }}</div>
    @endif

    <div class="max-w-3xl space-y-5">
        @if ($connection === null)
            <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
                <h2 class="font-medium text-slate-900">Not connected</h2>
                <p class="text-sm text-slate-600">
                    Messages currently go through <code>{{ $driver }}</code>{{ $enabled ? '' : ' - and WHATSAPP_ENABLED is off, so nothing is sent' }}.
                </p>
                <p class="text-sm text-slate-600">
                    You will sign in to QuikPair and choose <strong>Allow</strong>. Our own number must already be connected there
                    (WhatsApp → Connection). To send one-time codes, also turn on <strong>Allow paid messages</strong> on that screen -
                    codes are template messages, which Meta charges for.
                </p>
                <form method="POST" action="{{ route('admin.whatsapp.connect') }}">
                    @csrf
                    <button type="submit" class="rounded bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">
                        Connect with QuikPair
                    </button>
                </form>
            </div>
        @else
            <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-3">
                <div class="flex items-center justify-between">
                    <h2 class="font-medium text-slate-900">Connected to QuikPair</h2>
                    <span class="{{ $badge(true) }}">Sending through QuikPair</span>
                </div>
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 text-sm">
                    <dt class="text-slate-500">Number</dt>
                    <dd>{{ $connection->display_phone_number ?? '—' }} {{ $connection->verified_name ? '· '.$connection->verified_name : '' }}</dd>
                    <dt class="text-slate-500">Status</dt>
                    <dd>{{ $connection->account_status ?? '—' }} · quality {{ $connection->quality_rating ?? '—' }}</dd>
                    <dt class="text-slate-500">Paid messages (OTP templates)</dt>
                    <dd><span class="{{ $badge($connection->allow_paid) }}">{{ $connection->allow_paid ? 'Allowed' : 'Not allowed' }}</span></dd>
                    <dt class="text-slate-500">Inbound webhook</dt>
                    <dd>
                        @if ($connection->webhook_secret)
                            <span class="{{ $badge(true) }}">Registered</span>
                        @else
                            <span class="{{ $badge(false) }}">Not registered</span>
                            <span class="block text-xs text-slate-500 mt-1">{{ $connection->webhook_error }}</span>
                        @endif
                        <span class="block text-xs text-slate-500 mt-1 break-all">{{ $webhookUrl }}</span>
                    </dd>
                    <dt class="text-slate-500">OTP template</dt>
                    <dd>
                        <code>{{ $connection->otp_template_name ?? '—' }}</code>
                        <span class="{{ $badge($connection->otpTemplateApproved()) }}">{{ $connection->otp_template_status ?? 'Not created' }}</span>
                        @if ($connection->otp_template_error)
                            <span class="block text-xs text-slate-500 mt-1">{{ $connection->otp_template_error }}</span>
                        @endif
                    </dd>
                    <dt class="text-slate-500">Last refreshed</dt>
                    <dd>{{ $connection->synced_at?->diffForHumans() ?? '—' }}</dd>
                </dl>

                @if (! $connection->otpTemplateApproved())
                    <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded p-2">
                        Until Meta approves the template, OTP codes go out as plain text, which only reaches people who have
                        messaged us in the last 24 hours. "Verify with WhatsApp" works now - it needs no template.
                    </p>
                @endif

                <div class="flex flex-wrap gap-2 pt-2">
                    <form method="POST" action="{{ route('admin.whatsapp.refresh') }}">@csrf
                        <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">Refresh</button>
                    </form>
                    @if (! $connection->webhook_secret || ! $connection->otp_template_status)
                        <form method="POST" action="{{ route('admin.whatsapp.retry') }}">@csrf
                            <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">Retry setup</button>
                        </form>
                    @endif
                    @if ($connection->webhook_endpoint_id)
                        <form method="POST" action="{{ route('admin.whatsapp.test') }}">@csrf
                            <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">Send test event</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('admin.whatsapp.connect') }}">@csrf
                        <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">Reconnect</button>
                    </form>
                    <form method="POST" action="{{ route('admin.whatsapp.disconnect') }}"
                          onsubmit="return confirm('Disconnect QuikPair? Messages will go back to {{ config('whatsapp.default') }}.')">
                        @csrf @method('DELETE')
                        <button class="rounded border border-red-300 px-3 py-1.5 text-sm text-red-700 hover:bg-red-50">Disconnect</button>
                    </form>
                </div>
            </div>
        @endif

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 text-sm text-slate-600">
            Phone verification is currently <strong>{{ $method->label() }}</strong>.
            Change it under <a class="underline" href="{{ route('admin.settings.index') }}">Settings</a>.
        </div>
    </div>
@endsection
