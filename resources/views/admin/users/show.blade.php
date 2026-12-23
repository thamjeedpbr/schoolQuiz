@extends('admin.layout')

@php
    /** A time as "3 hours ago", with the exact moment on hover - or a dash. */
    $when = function ($at, string $never = '—'): string {
        if ($at === null) {
            return '<span class="text-slate-400">'.e($never).'</span>';
        }
        $at = \Carbon\CarbonImmutable::parse($at);

        return '<span title="'.e($at->format('d M Y, h:i A')).'">'.e($at->diffForHumans()).'</span>';
    };
    $date = fn ($at): string => $at === null ? '—' : \Carbon\CarbonImmutable::parse($at)->format('d M Y, h:i A');
    // This child's own plan, in their exam category - each child has their own.
    $subscription = $student->currentSubscription();
    $card = 'bg-white border border-slate-200 rounded shadow-sm';
    $maxDay = max(1, collect($daily)->max('answered'));
    $minutes = intdiv($student->total_time_ms, 60000);
@endphp

@section('title', $student->name)
@section('heading', $student->name)
@section('subheading', 'Class '.$student->grade?->number.' · '.($student->examCategory?->code ?? 'no exam category').' · '.($student->schoolLabel() ?? 'no school'))

@section('actions')
    <a href="{{ route('admin.users.index') }}" class="text-sm text-slate-600 underline">Back to students</a>
    @can('manage-records', App\Models\Student::class)
        <a href="{{ route('admin.users.edit', $student) }}" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">Edit profile</a>
    @endcan
@endsection

@section('content')
    {{-- Jump links: the page is long, and support usually wants one part of it. --}}
    <nav class="flex flex-wrap gap-2 text-sm">
        @foreach (['summary' => 'Summary', 'activity' => 'Activity', 'sign-ins' => 'Devices & sign-ins', 'profile' => 'Profile & account', 'certificates' => 'Certificates', 'progress' => 'Progress', 'help' => 'Help desk', 'status' => 'Status'] as $anchor => $label)
            <a href="#{{ $anchor }}" class="rounded-full border border-slate-300 bg-white px-3 py-1 text-slate-700 hover:bg-slate-50">{{ $label }}</a>
        @endforeach
    </nav>

    {{-- ===== Summary ===== --}}
    <section id="summary" class="space-y-4 scroll-mt-16">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                'Last answered' => $when($activity['last_answer_at'], 'Never'),
                'Last signed in' => $when($activity['last_sign_in_at'], 'Never'),
                'Last used the app' => $when($activity['last_app_use_at'], 'No current sign-in'),
                'Last WhatsApp message' => $when($activity['last_whatsapp_at'], 'Never'),
            ] as $label => $value)
                <div class="{{ $card }} p-4">
                    <p class="text-sm text-slate-500">{{ $label }}</p>
                    <p class="mt-1 text-lg font-semibold text-slate-900">{!! $value !!}</p>
                    @if ($label === 'Last used the app' && $activity['last_app_use_device']?->title())
                        <p class="mt-1 text-xs text-slate-500">on {{ $activity['last_app_use_device']->title() }}</p>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="grid gap-4 grid-cols-2 sm:grid-cols-4 lg:grid-cols-6">
            @foreach ([
                'Points' => number_format($student->points_total),
                'XP' => number_format($student->xp_total),
                'Level' => $student->level,
                'Coins' => number_format($student->coins),
                'Day streak' => $student->streak_current.' (best '.$student->streak_best.')',
                'Answered' => number_format($student->total_answered),
                'Correct' => number_format($student->total_correct),
                'Wrong' => number_format($student->total_wrong),
                'Accuracy' => $student->accuracy.'%',
                'Days active' => number_format($activity['days_active']),
                'Time spent' => $minutes >= 60 ? intdiv($minutes, 60).'h '.($minutes % 60).'m' : $minutes.'m',
                'Badges' => $badges->count(),
                'Certificates now' => count($titles),
            ] as $label => $value)
                <div class="{{ $card }} p-3">
                    <p class="text-xs text-slate-500">{{ $label }}</p>
                    <p class="mt-0.5 text-base font-semibold text-slate-900">{{ $value }}</p>
                </div>
            @endforeach
        </div>
    </section>

    {{-- ===== Activity ===== --}}
    <section id="activity" class="{{ $card }} scroll-mt-16">
        <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-baseline justify-between gap-2">
            <div>
                <h2 class="font-medium text-slate-900">Activity, last {{ count($daily) }} days</h2>
                <p class="text-xs text-slate-500">Questions answered each day (India time). Hover a bar for the day's figures.</p>
            </div>
            <p class="text-xs text-slate-600">
                First answer: {{ $date($activity['first_answer_at']) }}
            </p>
        </div>
        <div class="px-4 pt-4 pb-2">
            <div class="flex h-32 items-end gap-1" role="img" aria-label="Questions answered per day">
                @foreach ($daily as $day)
                    <div class="group relative flex h-full flex-1 items-end"
                         title="{{ $day['date']->format('D d M') }}: {{ $day['answered'] }} answered, {{ $day['correct'] }} right, {{ $day['points'] }} pts">
                        <div class="w-full rounded-t {{ $day['answered'] > 0 ? 'bg-violet-500 group-hover:bg-violet-600' : 'bg-slate-100' }}"
                             style="height: {{ $day['answered'] > 0 ? max(4, (int) round($day['answered'] / $maxDay * 100)) : 2 }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-xs text-slate-500">
                <span>{{ $daily[0]['date']->format('d M') }}</span>
                <span>Today</span>
            </div>
        </div>
    </section>

    {{-- ===== Sign-ins ===== --}}
    <section id="sign-ins" class="grid gap-4 lg:grid-cols-3 scroll-mt-16">
        <div class="{{ $card }} lg:col-span-2">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Sign-in history</h2>
                <p class="text-xs text-slate-500">
                    Every sign-in to this account and how it happened.
                    @if ($signInMethods->isNotEmpty())
                        Usually:
                        @foreach ($signInMethods as $method => $times)
                            <span class="whitespace-nowrap">{{ \App\Enums\SignInMethod::tryFrom($method)?->label() ?? $method }} ({{ $times }})</span>@if (! $loop->last), @endif
                        @endforeach
                    @endif
                </p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600 text-left">
                    <tr>
                        <th class="px-4 py-2 font-medium">When</th>
                        <th class="px-4 py-2 font-medium">How</th>
                        <th class="px-4 py-2 font-medium">Device</th>
                        <th class="px-4 py-2 font-medium">IP address</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                    @forelse ($signIns as $signIn)
                        <tr>
                            <td class="px-4 py-2 whitespace-nowrap">{!! $when($signIn->created_at) !!}</td>
                            <td class="px-4 py-2 whitespace-nowrap">
                                <span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-medium text-slate-700">{{ $signIn->method->label() }}</span>
                            </td>
                            <td class="px-4 py-2">
                                <x-admin.device :device="$signIn->clientDevice()" :name="$signIn->device_name" :user-agent="$signIn->user_agent" />
                            </td>
                            <td class="px-4 py-2 font-mono text-xs">{{ $signIn->ip_address ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">
                            No sign-ins recorded yet. Sign-ins are logged from this release onwards.
                        </td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="space-y-4">
            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Signed-in devices</h2>
                    <p class="text-xs text-slate-500">Tokens still valid. A password reset signs all of them out.</p>
                </div>
                <ul class="divide-y divide-slate-100 text-sm">
                    @forelse ($tokens as $token)
                        <li class="px-4 py-3">
                            <x-admin.device :device="$token->clientDevice()" :name="$token->name" :user-agent="$token->user_agent">
                                <p class="text-xs text-slate-500">
                                    {{ $token->student?->name ?? 'Account only' }} &middot; last used {!! $when($token->last_used_at, 'never') !!}
                                </p>
                                <p class="text-xs text-slate-500">
                                    Signed in {{ $date($token->created_at) }}@if ($token->ip_address) &middot; IP {{ $token->ip_address }}@endif
                                </p>
                                @if ($token->pushDevice)
                                    <p class="mt-1 text-xs text-emerald-700">Notifications on</p>
                                @endif
                            </x-admin.device>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-center text-slate-500">Not signed in anywhere.</li>
                    @endforelse
                </ul>
            </div>

            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Notification devices</h2>
                    <p class="text-xs text-slate-500">Where push notifications for this account are sent.</p>
                </div>
                <ul class="divide-y divide-slate-100 text-sm">
                    @forelse ($devices as $device)
                        <li class="px-4 py-3">
                            <x-admin.device :device="$device->clientDevice()">
                                <p class="text-xs text-slate-500">
                                    @if ($device->locale) In {{ $device->locale === 'ml' ? 'Malayalam' : 'English' }} &middot; @endif
                                    last push {!! $when($device->last_push_at, 'none yet') !!}
                                </p>
                                <p class="text-xs text-slate-500">
                                    Registered {{ $date($device->created_at) }} &middot; last seen {!! $when($device->last_used_at, 'never') !!}
                                </p>
                            </x-admin.device>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-center text-slate-500">No devices registered.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </section>

    {{-- ===== Profile & account ===== --}}
    <section id="profile" class="grid gap-4 lg:grid-cols-2 scroll-mt-16">
        <div class="{{ $card }}">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Student profile</h2>
            </div>
            <dl class="divide-y divide-slate-100 text-sm">
                @foreach ([
                    'Name' => $student->name,
                    'Student ID' => '#'.$student->id,
                    'Gender' => $student->gender ? ucfirst($student->gender) : '—',
                    'Date of birth' => $student->dob ? $student->dob->format('d M Y').' (age '.$student->dob->age.')' : '—',
                    'Class' => $student->grade ? 'Class '.$student->grade->number : '—',
                    'Medium' => $student->medium_preference->label(),
                    'Exam category' => ($student->examCategory?->code ?? '—').($student->exam_category_locked ? ' (set by hand)' : ''),
                    'School' => $student->schoolLabel() ?? '—',
                    'Sub-district' => $student->subDistrict?->name_en ?? '—',
                    'District' => $student->district?->name_en ?? '—',
                    'State' => $student->state?->name_en ?? '—',
                    'Joined' => $date($student->created_at),
                ] as $label => $value)
                    <div class="grid grid-cols-3 gap-2 px-4 py-2">
                        <dt class="text-slate-500">{{ $label }}</dt>
                        <dd class="col-span-2 text-slate-900">{{ $value }}</dd>
                    </div>
                @endforeach
                @if ($student->missingProfile() !== [])
                    <div class="px-4 py-2 bg-amber-50 text-amber-800 text-xs">
                        Profile incomplete. Missing: {{ implode(', ', $student->missingProfile()) }}.
                    </div>
                @endif
            </dl>
        </div>

        <div class="{{ $card }}">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Account</h2>
                <p class="text-xs text-slate-500">The login this child is on. The account holds the credentials and pays; each child has their own plan.</p>
            </div>
            <dl class="divide-y divide-slate-100 text-sm">
                @foreach ([
                    'Account name' => $account?->name ?? '—',
                    'Email' => ($account?->email ?? '—').($account?->email_verified_at ? ' (verified)' : ''),
                    'Phone / WhatsApp' => ($account?->phone ?? '—').($account?->phone_verified_at ? ' (verified)' : ''),
                    'Account status' => $account?->status->label() ?? '—',
                    'Account created' => $date($account?->created_at),
                ] as $label => $value)
                    <div class="grid grid-cols-3 gap-2 px-4 py-2">
                        <dt class="text-slate-500">{{ $label }}</dt>
                        <dd class="col-span-2 text-slate-900 break-words">{{ $value }}</dd>
                    </div>
                @endforeach
                <div class="grid grid-cols-3 gap-2 px-4 py-2">
                    <dt class="text-slate-500">Subscription</dt>
                    <dd class="col-span-2 text-slate-900">
                        @if ($subscription)
                            {{ $subscription->plan?->translate('name') ?? 'No plan' }} &middot;
                            <span class="rounded px-1.5 py-0.5 text-xs font-medium {{ $subscription->isEntitled() ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                                {{ $subscription->isEntitled() ? $subscription->status->label() : 'Lapsed' }}
                            </span>
                            <span class="block text-xs text-slate-500">
                                {{ $subscription->isEntitled() ? 'until' : 'ended' }} {{ $subscription->ends_at->format('d M Y') }}
                                @if ($subscription->isEntitled()) ({{ $subscription->daysRemaining() }} days left) @endif
                            </span>
                        @else
                            <span class="text-slate-500">None (lapsed)</span>
                        @endif
                        @if ($account && auth()->user()->can('manage-records', App\Models\Subscription::class))
                            <a href="{{ route('admin.subscriptions.show', ['user' => $account, 'student' => $student->id]) }}" class="block text-xs text-slate-700 underline">Manage {{ $student->name }}'s plan</a>
                        @endif
                    </dd>
                </div>
                <div class="grid grid-cols-3 gap-2 px-4 py-2">
                    <dt class="text-slate-500">WhatsApp chat</dt>
                    <dd class="col-span-2 text-slate-900">
                        @if ($activity['whatsapp_phone'])
                            {{ $activity['whatsapp_phone'] }} &middot; last message {!! $when($activity['last_whatsapp_at'], 'never') !!}
                        @else
                            <span class="text-slate-500">Has not messaged us</span>
                        @endif
                    </dd>
                </div>
                <div class="grid grid-cols-3 gap-2 px-4 py-2">
                    <dt class="text-slate-500">Other children</dt>
                    <dd class="col-span-2 text-slate-900">
                        @forelse ($siblings as $sibling)
                            <a href="{{ route('admin.users.show', $sibling) }}" class="underline">{{ $sibling->name }}</a>
                            <span class="text-xs text-slate-500">(Class {{ $sibling->grade?->number }})</span>@if (! $loop->last), @endif
                        @empty
                            <span class="text-slate-500">None</span>
                        @endforelse
                    </dd>
                </div>
            </dl>
        </div>
    </section>

    {{-- ===== Certificates ===== --}}
    <section id="certificates" class="grid gap-4 lg:grid-cols-2 scroll-mt-16">
        <div class="{{ $card }}">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Certificates held now</h2>
                <p class="text-xs text-slate-500">
                    Top {{ config('quiz.ranking.certificate_max_rank') }} on a live board, current period. They change as the boards refresh.
                </p>
            </div>
            @if (! $certificatesEnabled)
                <p class="px-4 py-6 text-center text-sm text-slate-500">Certificates are switched off under System &rarr; Settings.</p>
            @else
                <ul class="divide-y divide-slate-100 text-sm">
                    @forelse ($titles as $title)
                        <li class="px-4 py-2 flex items-center justify-between gap-3">
                            <div>
                                <p class="text-slate-800">{{ $title['text'] }}</p>
                                <p class="text-xs text-slate-500">{{ number_format($title['points']) }} pts &middot; {{ $title['out_of'] }} on the board</p>
                            </div>
                            <a href="{{ route('admin.users.certificate', [$student, $title['index']]) }}" target="_blank" rel="noopener"
                               class="shrink-0 rounded border border-slate-300 px-2.5 py-1 text-xs text-slate-700 hover:bg-slate-50">View certificate</a>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-center text-slate-500">Not in the top places of any board right now.</li>
                    @endforelse
                </ul>
            @endif
        </div>

        <div class="{{ $card }}">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Topper awards</h2>
                <p class="text-xs text-slate-500">Permanent: their place when a period closed.</p>
            </div>
            <ul class="divide-y divide-slate-100 text-sm max-h-80 overflow-y-auto">
                @forelse ($awards as $award)
                    <li class="px-4 py-2 flex justify-between gap-3">
                        <span>
                            {{ \App\Support\TopperTitleText::ordinal($award->rank) }} &middot;
                            {{ $award->scope->label() }}, {{ $award->period->label() }}
                            <span class="text-xs text-slate-500">({{ $award->period_key }})</span>
                        </span>
                        <span class="text-xs text-slate-500 whitespace-nowrap">{{ number_format($award->points) }} pts</span>
                    </li>
                @empty
                    <li class="px-4 py-6 text-center text-slate-500">No awards yet.</li>
                @endforelse
            </ul>
        </div>
    </section>

    {{-- ===== Progress ===== --}}
    <section id="progress" class="space-y-4 scroll-mt-16">
        <div class="grid gap-4 lg:grid-cols-3">
            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Place on the boards</h2>
                    <p class="text-xs text-slate-500">All subjects, current period.</p>
                </div>
                @php $periods = [\App\Enums\RankPeriod::Daily, \App\Enums\RankPeriod::Weekly, \App\Enums\RankPeriod::Monthly, \App\Enums\RankPeriod::AllTime]; @endphp
                <div class="overflow-x-auto"><table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600 text-left">
                    <tr>
                        <th class="px-3 py-2 font-medium">Board</th>
                        @foreach ($periods as $period)
                            <th class="px-2 py-2 font-medium text-right">{{ ['daily' => 'Today', 'weekly' => 'Week', 'monthly' => 'Month', 'all_time' => 'Ever'][$period->value] }}</th>
                        @endforeach
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                    @foreach (\App\Enums\RankScope::cases() as $scope)
                        <tr>
                            <td class="px-3 py-1.5">{{ $scope->label() }}</td>
                            @foreach ($periods as $period)
                                @php $entry = $ranks[$scope->value][$period->value] ?? null; @endphp
                                <td class="px-2 py-1.5 text-right {{ $entry && $entry->rank <= 10 ? 'font-semibold text-violet-700' : '' }}">
                                    {{ $entry ? '#'.$entry->rank : '—' }}
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </div>

            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Question bank</h2>
                </div>
                <dl class="divide-y divide-slate-100 text-sm">
                    @foreach ([
                        'Retired (answered right)' => $questionStates['correct'] ?? 0,
                        'Still wrong, coming back' => $questionStates['wrong'] ?? 0,
                        'Handed out, unanswered' => $questionStates['served'] ?? 0,
                    ] as $label => $value)
                        <div class="flex justify-between px-4 py-2"><dt class="text-slate-500">{{ $label }}</dt><dd>{{ number_format($value) }}</dd></div>
                    @endforeach
                </dl>
                <div class="px-4 py-3 border-t border-slate-200">
                    <h3 class="text-sm font-medium text-slate-900">Daily quiz</h3>
                </div>
                <dl class="divide-y divide-slate-100 text-sm">
                    @foreach ([
                        'Days played' => number_format($dailyQuiz['days']),
                        'Answered' => number_format($dailyQuiz['answered']).' ('.number_format($dailyQuiz['correct']).' right)',
                        'Points earned' => number_format($dailyQuiz['points']),
                    ] as $label => $value)
                        <div class="flex justify-between px-4 py-2"><dt class="text-slate-500">{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                    <div class="flex justify-between px-4 py-2"><dt class="text-slate-500">Last played</dt><dd>{!! $when($dailyQuiz['last_played_at'], 'Never') !!}</dd></div>
                </dl>
            </div>

            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Badges earned</h2>
                </div>
                <ul class="divide-y divide-slate-100 text-sm max-h-64 overflow-y-auto">
                    @forelse ($badges as $badge)
                        <li class="px-4 py-2 flex justify-between gap-3">
                            <span>{{ $badge->translate('name') }}</span>
                            <span class="text-xs text-slate-500 whitespace-nowrap">{{ $badge->pivot->earned_at ? \Carbon\CarbonImmutable::parse($badge->pivot->earned_at)->format('d M Y') : '' }}</span>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-center text-slate-500">No badges yet.</li>
                    @endforelse
                </ul>
                <div class="px-4 py-3 border-t border-slate-200">
                    <h3 class="text-sm font-medium text-slate-900">Recent rewards claimed</h3>
                </div>
                <ul class="divide-y divide-slate-100 text-sm">
                    @forelse ($rewardClaims as $claim)
                        <li class="px-4 py-2 flex justify-between gap-3">
                            <span>{{ $claim->reward?->translate('name') ?? 'Reward' }}</span>
                            <span class="text-xs text-slate-500 whitespace-nowrap">{{ $date($claim->created_at) }}</span>
                        </li>
                    @empty
                        <li class="px-4 py-4 text-center text-slate-500">None.</li>
                    @endforelse
                </ul>
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Subjects</h2>
                    <p class="text-xs text-slate-500">The band a student sits in decides which questions they are served next.</p>
                </div>
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600 text-left">
                    <tr>
                        <th class="px-4 py-2 font-medium">Subject</th>
                        <th class="px-4 py-2 font-medium">Band</th>
                        <th class="px-4 py-2 font-medium text-right">Answered</th>
                        <th class="px-4 py-2 font-medium text-right">Accuracy</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                    @forelse ($subjects as $progress)
                        <tr>
                            <td class="px-4 py-2">{{ $progress->subject?->translate('name') }}</td>
                            <td class="px-4 py-2">{{ $progress->current_difficulty->label() }}</td>
                            <td class="px-4 py-2 text-right">{{ $progress->answered }}</td>
                            <td class="px-4 py-2 text-right">{{ $progress->accuracy }}%</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">No activity yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            <div class="{{ $card }}">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h2 class="font-medium text-slate-900">Recent answers</h2>
                </div>
                <ul class="divide-y divide-slate-100 text-sm max-h-96 overflow-y-auto">
                    @forelse ($recent as $response)
                        <li class="px-4 py-2 flex items-start gap-3">
                            <span class="mt-0.5 shrink-0 rounded px-1.5 py-0.5 text-xs font-medium {{ $response->is_correct ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                                {{ $response->is_correct ? 'right' : 'wrong' }}
                            </span>
                            <div class="min-w-0">
                                <p class="text-slate-800">{{ \Illuminate\Support\Str::limit($response->question?->body, 70) }}</p>
                                <p class="text-xs text-slate-500">
                                    attempt {{ $response->attempt_number }} &middot;
                                    {{ $response->points_awarded }} pts &middot;
                                    {!! $when($response->answered_at) !!}
                                </p>
                            </div>
                        </li>
                    @empty
                        <li class="px-4 py-8 text-center text-slate-500">No answers yet.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </section>

    {{-- ===== Help desk ===== --}}
    <section id="help" class="{{ $card }} scroll-mt-16">
        <div class="px-4 py-3 border-b border-slate-200">
            <h2 class="font-medium text-slate-900">Help desk</h2>
        </div>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($tickets as $ticket)
                <li class="px-4 py-2 flex items-center justify-between gap-3">
                    <a href="{{ route('admin.support.show', $ticket) }}" class="min-w-0 hover:underline">
                        <span class="text-slate-800">#{{ $ticket->id }} &middot; {{ $ticket->category->label() }}</span>
                        <span class="block truncate text-xs text-slate-500">{{ $ticket->last_message_preview }}</span>
                    </a>
                    <span class="shrink-0 text-xs text-slate-500">{{ $ticket->status->label() }} &middot; {!! $when($ticket->last_message_at ?? $ticket->created_at) !!}</span>
                </li>
            @empty
                <li class="px-4 py-6 text-center text-slate-500">Has not contacted the help desk.</li>
            @endforelse
        </ul>
    </section>

    {{-- ===== Status ===== --}}
    <section id="status" class="{{ $card }} p-5 max-w-md scroll-mt-16">
        <h2 class="font-medium text-slate-900">Student status</h2>
        <p class="text-xs text-slate-500 mb-3">A suspended student cannot sign in. Their answers and history are kept.</p>

        <form method="POST" action="{{ route('admin.users.status', $student) }}" class="flex items-end gap-2">
            @csrf
            @method('PATCH')
            <div class="flex-1">
                <x-admin.field name="status" label="Status" type="select" required
                               :options="$statuses" :value="$student->status->value" />
            </div>
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Save</button>
        </form>
    </section>
@endsection
