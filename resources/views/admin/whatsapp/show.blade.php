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

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4" id="assistant">
            <div class="flex items-center justify-between">
                <h2 class="font-medium text-slate-900">WhatsApp assistant</h2>
                @if ($assistantWorking)
                    <span class="{{ $badge(true) }}">On - answering</span>
                @elseif ($assistantOn)
                    <span class="{{ $badge(false) }}">On, but paused - WhatsApp not connected</span>
                @else
                    <span class="{{ $badge(false) }}">Off</span>
                @endif
            </div>

            <p class="text-sm text-slate-600">
                Answers families who message our number. Nothing is sent to anybody who has not written to us first.
            </p>

            <div class="grid gap-4 sm:grid-cols-2 text-sm text-slate-700">
                <div>
                    <h3 class="font-medium text-slate-900">A registered family says "hi"</h3>
                    <ul class="mt-1 list-disc pl-5 space-y-1">
                        <li>Greeted by the child's name, with a menu.</li>
                        <li><strong>Daily Quiz</strong> - for every child, paid or not, once a day. Afterwards they are told how long until the next one.</li>
                        <li><strong>Answer questions</strong> - sets of {{ \App\Services\WhatsappAssistant\QuizQuestions::setSize() }} from the child's own feed, scored like the app. @if (\App\Services\WhatsappAssistant\QuizQuestions::freeLimit() > 0) Without a paid plan: {{ \App\Services\WhatsappAssistant\QuizQuestions::freeLimit() }} a day, then Subscribe. @else Paid plans only: a trial or no plan has the Daily Quiz. @endif</li>
                        <li><strong>My certificate</strong> - while the child is in a top ten.</li>
                        <li><strong>Subscribe</strong> - on a trial or after the plan ends.</li>
                        <li><strong>Open the app</strong> and <strong>Reset password</strong>.</li>
                        <li>Each answer is a button that signs them in on the website - no password, works once, for {{ config('quiz.whatsapp_assistant.link_minutes') }} minutes ({{ config('quiz.whatsapp_assistant.reset_link_minutes') }} for a reset).</li>
                        <li>After paying, a "Payment received" message.</li>
                    </ul>
                </div>
                <div>
                    <h3 class="font-medium text-slate-900">A number with no account</h3>
                    <ul class="mt-1 list-disc pl-5 space-y-1">
                        <li><strong>Try questions</strong> - a free demo: class, medium, {{ \App\Services\WhatsappAssistant\QuizQuestions::setSize() }} questions, a score. Nothing is saved; {{ config('quiz.whatsapp_assistant.demos_per_day') }} demos a day per number.</li>
                        <li><strong>Register</strong> - sign up inside WhatsApp, as a form or step by step in the chat (below). No password is asked in the chat; a "Choose a password" button follows.</li>
                    </ul>
                </div>
            </div>

            <form method="POST" action="{{ route('admin.whatsapp.assistant') }}" class="flex items-center gap-3">
                @csrf
                <input type="hidden" name="on" value="{{ $assistantOn ? 0 : 1 }}">
                <button type="submit"
                        @disabled(! $assistantOn && $connection === null)
                        class="rounded px-4 py-2 text-sm font-medium {{ $assistantOn ? 'border border-slate-300 hover:bg-slate-50' : 'bg-emerald-600 text-white hover:bg-emerald-700 disabled:opacity-50' }}">
                    {{ $assistantOn ? 'Turn the assistant off' : 'Turn the assistant on' }}
                </button>
                @if ($connection === null)
                    <span class="text-sm text-slate-500">Connect QuikPair first.</span>
                @endif
            </form>

            @if ($connection !== null && $connection->abilities !== null && ! in_array('media:write', $connection->abilities, true))
                <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded p-2">
                    This QuikPair key cannot upload pictures, so certificates go to WhatsApp as a link it has to fetch
                    from this server - which some hosting blocks. Press <strong>Reconnect</strong> above and choose
                    <strong>Allow</strong> to let them go as uploaded pictures.
                </p>
            @endif

            @php($siteHost = parse_url($siteUrl, PHP_URL_HOST))
            @if (! str_starts_with($siteUrl, 'https://') || in_array($siteHost, ['localhost', '127.0.0.1'], true))
                <p class="text-sm text-red-800 bg-red-50 border border-red-200 rounded p-2">
                    The buttons in WhatsApp open <code>{{ $siteUrl }}</code>, which families cannot reach. Set
                    <code>FRONTEND_URL</code> on this server to the live website (for example <code>https://hywill.in</code>)
                    and run <code>php artisan config:cache</code>.
                </p>
            @else
                <p class="text-sm text-slate-600">Buttons open <code>{{ $siteUrl }}</code>.</p>
            @endif

            <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded p-2">
                In QuikPair, turn off <strong>auto-replies</strong> and the <strong>self-service menu</strong> for this number
                (or turn on <strong>WhatsApp → Settings → API only</strong>). Left on, families get two answers to every message.
            </p>

            <form method="POST" action="{{ route('admin.whatsapp.assistant.style') }}" class="border-t border-slate-200 pt-4 space-y-3">
                @csrf
                <h3 class="font-medium text-slate-900">Form or chat</h3>
                <p class="text-sm text-slate-600">
                    A <strong>form</strong> opens inside WhatsApp, a screen at a time. <strong>Chat</strong> asks the same things as
                    messages with buttons and lists. A form is only used once Meta has published it - until then, and if it
                    is ever blocked, the chat is used automatically.
                </p>
                <div class="grid gap-3 sm:grid-cols-2 text-sm">
                    @foreach (['quiz' => 'Questions', 'register' => 'Sign-up'] as $key => $label)
                        <label class="block">
                            <span class="text-slate-700 font-medium">{{ $label }}</span>
                            <select name="{{ $key }}" class="mt-1 block w-full rounded border-slate-300 text-sm">
                                <option value="form" @selected($forms[$key]['byForm'])>WhatsApp form (when published)</option>
                                <option value="chat" @selected(! $forms[$key]['byForm'])>Chat messages</option>
                            </select>
                        </label>
                    @endforeach
                </div>
                <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">Save</button>
            </form>

            @if ($connection !== null)
                @foreach ([
                    'quiz' => ['Questions form', 'One question per screen with the result of the last one at the top, and a score at the end. Used for the free demo (class and medium first) and for registered children - served and scored exactly as in the app.'],
                    'register' => ['Registration form', 'Parent and child, class and medium, district → sub-district → school, then a password. Same rules as the website; the WhatsApp number is the login and counts as verified.'],
                ] as $form => [$label, $about])
                    <div class="border-t border-slate-200 pt-4 space-y-2">
                        <div class="flex items-center justify-between">
                            <h3 class="font-medium text-slate-900">{{ $label }}</h3>
                            @if ($connection->formReady($form))
                                <span class="{{ $badge(true) }}">Published{{ $forms[$form]['byForm'] ? ' - in use' : ' - chat chosen instead' }}</span>
                            @elseif ($connection->getAttribute($form.'_flow_status'))
                                <span class="{{ $badge(false) }}">{{ ucfirst($connection->getAttribute($form.'_flow_status')) }} - chat used meanwhile</span>
                            @else
                                <span class="{{ $badge(false) }}">Not set up - chat used meanwhile</span>
                            @endif
                        </div>
                        <p class="text-sm text-slate-600">
                            {{ $about }}
                            QuikPair forwards each screen to <span class="break-all"><code>{{ $forms[$form]['url'] }}</code></span>, which must be public https.
                        </p>
                        @if ($connection->getAttribute($form.'_flow_errors'))
                            <div class="text-sm text-red-800 bg-red-50 border border-red-200 rounded p-2">
                                Problems:
                                <ul class="list-disc pl-5">
                                    @foreach ($connection->getAttribute($form.'_flow_errors') as $problem)
                                        <li>{{ is_array($problem) ? ($problem['message'] ?? json_encode($problem)) : $problem }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        <form method="POST" action="{{ route('admin.whatsapp.forms.setup', $form) }}">
                            @csrf
                            <button class="rounded border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50">
                                {{ $connection->getAttribute($form.'_flow_id') ? 'Set the form up again' : 'Set up the form' }}
                            </button>
                        </form>
                    </div>
                @endforeach
                <p class="text-xs text-slate-500">Both forms are created on their own when QuikPair is connected. Meta reviews them; <strong>Refresh</strong> above picks up the result.</p>
            @endif
        </div>

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 text-sm text-slate-600">
            Phone verification is currently <strong>{{ $method->label() }}</strong>.
            Change it under <a class="underline" href="{{ route('admin.settings.index') }}">Settings</a>.
        </div>
    </div>
@endsection
