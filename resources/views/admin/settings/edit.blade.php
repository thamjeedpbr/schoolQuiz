@extends('admin.layout')

@section('title', 'Settings')
@section('heading', 'Settings')
@section('subheading', 'Site-wide switches. Changes take effect for students straight away.')

@section('content')
    <x-admin.jump-links :links="['answers' => 'Answers', 'screenshots-in-the-app' => 'Screenshots in the app', 'certificates' => 'Certificates', 'levels' => 'Levels', 'leaderboards' => 'Leaderboards', 'phone-verification' => 'Phone verification', 'whatsapp-assistant' => 'WhatsApp assistant', 'complete-profiles' => 'Complete profiles', 'storage' => 'Uploads and storage']" />

    <form method="POST" data-guard action="{{ route('admin.settings.update') }}" class="max-w-3xl space-y-5">
        @csrf
        @method('PUT')

        <div id="answers" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Answers</h2>

            <x-admin.field name="show_answer_explanations" type="checkbox"
                           label="Show the explanation after a student answers"
                           :value="$showAnswerExplanations"
                           help="Off: no student sees any explanation. On: each question's explanation is shown, except on questions where “Show the explanation after answering” has been unticked." />
        </div>

        <div id="screenshots-in-the-app" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Screenshots in the app</h2>
            <p class="text-sm text-slate-500">
                Tick a screen to block it: a screenshot or screen recording of it comes out blank or is refused.
                Every screen left unticked can be captured.
            </p>

            <div class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                @foreach ($appScreens as $value => $label)
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        {{-- Hidden first so an unticked screen still posts a value. --}}
                        <input type="hidden" name="screenshot_blocked[{{ $value }}]" value="0">
                        <input type="checkbox" name="screenshot_blocked[{{ $value }}]" value="1"
                               class="mt-0.5 rounded border-slate-300 text-slate-800 focus:ring-brand-200"
                               @checked((bool) old("screenshot_blocked.{$value}", in_array($value, $screenshotBlocked, true)))>
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>

            @error('screenshot_blocked')
                <p class="text-sm text-red-600">{{ $message }}</p>
            @enderror

            <p class="text-xs text-slate-500">
                Phones pick up a change the next time the app is opened. App versions from before this setting block
                every screen until they are updated. The website cannot block screenshots - no browser allows it.
            </p>
        </div>

        <div id="certificates" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Certificates</h2>

            <x-admin.field name="certificates_enabled" type="checkbox"
                           label="Let students download ranking certificates"
                           :value="$certificatesEnabled"
                           help="On: a student placed high enough on a board sees “Congratulations” on the home screen with their best certificate (how far down each board goes is set below), and the leaderboard offers a certificate for their own place on the board. Off: neither is shown in the app." />

            <x-admin.field name="certificate_rank_limit" type="number"
                           label="Leaderboard certificates go down to place"
                           :value="$certificateRankLimit"
                           help="10 gives a certificate to 1st to 10th only. -1 means no limit: every student on the board can download one. The home screen has its own limits, below." />

            <fieldset class="border-t border-slate-100 pt-4">
                <legend class="sr-only">Home screen certificate</legend>
                <p class="text-sm font-medium text-slate-700">Home screen certificate: show down to place</p>
                <p class="mt-1 text-xs text-slate-500">
                    5 shows it to 1st to 5th on that board. A student who qualifies on several sees one: any 1st place
                    first, then the first board in this order. The certificate sent on WhatsApp follows the same limits.
                </p>
                <div class="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-3">
                    @foreach (['overall' => 'Everyone on Hywill', 'state' => 'State', 'district' => 'District', 'sub_district' => 'Sub-district', 'school' => 'School', 'grade' => 'Class'] as $scope => $label)
                        <div>
                            <label for="home-rank-{{ $scope }}" class="block text-sm text-slate-700">{{ $label }}</label>
                            <input id="home-rank-{{ $scope }}" type="number" min="1" name="home_certificate_rank[{{ $scope }}]"
                                   value="{{ old('home_certificate_rank.'.$scope, $homeCertificateRanks[$scope]) }}"
                                   class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-brand-200">
                            @error('home_certificate_rank.'.$scope)
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </div>
            </fieldset>
        </div>

        <div id="levels" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Levels</h2>

            <x-admin.field name="level_endless_step" type="number" required
                           label="XP for each level past the last one"
                           :value="$levelEndlessStep"
                           help="Levels never run out. After the last level listed under Gamification → Levels, every further level costs this much XP. Raising it never takes a level away from a student." />
        </div>

        <div id="leaderboards" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Leaderboards</h2>
            <p class="text-sm text-slate-500">
                Ranks are worked out in batches, not on every answer. Pick how often each group of boards is
                rebuilt; the app and website show students “Updated 5 minutes ago” from this. “Every minute” is
                as live as it gets. The week, month, year and all-time boards add up every day of their period,
                so rebuilding them often costs the most - keep them hourly or slower once there are many students.
            </p>

            @foreach ($leaderboardGroups as $row)
                @php($key = 'leaderboard_refresh.'.$row['group']->value)
                <div class="border-t border-slate-100 pt-4 first-of-type:border-0 first-of-type:pt-0">
                    <label for="lb-{{ $row['group']->value }}" class="block text-sm font-medium text-slate-700">
                        {{ $row['group']->label() }}
                    </label>
                    <div class="mt-1 flex flex-wrap items-center gap-3">
                        <select id="lb-{{ $row['group']->value }}" name="leaderboard_refresh[{{ $row['group']->value }}]"
                                class="block rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-brand-200">
                            @foreach ($leaderboardIntervals as $minutes => $label)
                                <option value="{{ $minutes }}" @selected((int) old($key, $row['interval']) === $minutes)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <button type="submit" form="refresh-{{ $row['group']->value }}"
                                class="rounded border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                            Refresh now
                        </button>
                    </div>
                    <p class="mt-1 text-xs text-slate-500">
                        @if ($row['record']?->built_at)
                            Last rebuilt {{ $row['record']->built_at->diffForHumans() }}
                            ({{ $row['record']->built_at->format('j M, g:i a') }}) -
                            {{ number_format($row['record']->boards) }} boards, {{ number_format($row['record']->rows) }} rows,
                            took {{ number_format($row['record']->duration_ms / 1000, 1) }}s.
                        @else
                            Not rebuilt on this schedule yet.
                        @endif
                        @if ($row['next'])
                            Next: {{ $row['next']->format('j M, g:i a') }}.
                        @else
                            Next: within a minute.
                        @endif
                    </p>
                    @error($key)
                        <p class="text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            @endforeach

            <p class="text-xs text-slate-500">
                Needs the server's scheduler (one cron line running <code>php artisan schedule:run</code> every minute).
            </p>
        </div>

        @include('admin.settings._uploads')

        <div id="phone-verification" class="scroll-mt-4 card p-5 space-y-3">
            <h2 class="font-medium text-slate-900">Phone verification</h2>
            <p class="text-sm text-slate-500">
                How a phone number is proven at registration, phone login and password reset.
            </p>

            @foreach ($phoneVerificationOptions as $value => $label)
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="radio" name="phone_verification_method" value="{{ $value }}"
                           class="mt-1" @checked(old('phone_verification_method', $phoneVerificationMethod) === $value)>
                    <span>{{ $label }}</span>
                </label>
            @endforeach

            @error('phone_verification_method')
                <p class="text-sm text-red-600">{{ $message }}</p>
            @enderror

            @if ($whatsappPaused)
                <p class="text-sm text-red-700 bg-red-50 border border-red-200 rounded p-2">
                    "Verify with WhatsApp" is chosen but <strong>paused</strong>: WhatsApp is not connected, so
                    verification is off for now and families are not asked to prove their number. It comes back
                    on its own once you <a class="underline" href="{{ route('admin.whatsapp.show') }}">connect WhatsApp</a> again.
                </p>
            @endif

            @unless ($whatsappInboundReady || $whatsappPaused)
                <p class="text-sm text-amber-700 bg-amber-50 border border-amber-200 rounded p-2">
                    "Verify with WhatsApp" needs our number connected:
                    <a class="underline" href="{{ route('admin.whatsapp.show') }}">System → WhatsApp → Connect with QuikPair</a>.
                    Until then it cannot be chosen; pick OTP or leave verification off.
                </p>
            @endunless
        </div>

        <div id="whatsapp-assistant" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">WhatsApp assistant</h2>

            <x-admin.field name="whatsapp_assistant" type="checkbox"
                           label="Answer families who message our WhatsApp number"
                           :value="$whatsappAssistant"
                           help="On: a family who says “hi” gets a menu - their certificate, subscribe, open the app signed in, reset their password - with each link behind a button that works once, for one hour. A number with no account gets the sign-up link. After paying, a family who messaged us in the last day gets a “payment received” message. Turn off QuikPair's own auto-replies and self-service menu for this number (or turn on its “API only” setting), or families get two answers." />

            @error('whatsapp_assistant')
                <p class="text-sm text-red-600">{{ $message }}</p>
            @enderror

            @if ($whatsappAssistant && ! $whatsappCanConverse)
                <p class="text-sm text-red-700 bg-red-50 border border-red-200 rounded p-2">
                    The assistant is on but <strong>paused</strong>: WhatsApp is not connected, so nobody is answered.
                    It comes back on its own once you <a class="underline" href="{{ route('admin.whatsapp.show') }}">connect WhatsApp</a> again.
                </p>
            @elseif (! $whatsappCanConverse)
                <p class="text-sm text-amber-700 bg-amber-50 border border-amber-200 rounded p-2">
                    Needs WhatsApp connected:
                    <a class="underline" href="{{ route('admin.whatsapp.show') }}">System → WhatsApp → Connect with QuikPair</a>.
                </p>
            @endif
        </div>

        <div id="complete-profiles" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Complete profiles</h2>

            <x-admin.field name="require_complete_profile" type="checkbox"
                           label="Make older accounts add their WhatsApp number, gender and school before they carry on"
                           :value="$requireCompleteProfile"
                           help="On: the app refuses questions, quizzes, progress and leaderboards to an account missing any of them until it is filled in. The website always asks; turn this on only once the Flutter app with the “Complete your profile” screen is what families have installed, or older app builds will be stuck." />
        </div>

        {{-- Retired: each child carries their own plan, so there is no family plan to add a child to. --}}
        @if (\App\Support\AppSettings::extraStudentsEnabled())
        <div id="plans" class="scroll-mt-4 card p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Plans</h2>

            <x-admin.field name="extra_students_enabled" type="checkbox"
                           label="Let families add extra children beyond their plan"
                           :value="$extraStudentsEnabled"
                           help="Off: a family has exactly the children its plan includes. No extra-child price is shown or charged, and the extra-child fields are hidden on prices and subscriptions. Slots a family already has are kept." />
        </div>
        @endif

        <div class="sticky bottom-0 z-10 -mx-1 flex items-center gap-3 bg-slate-100/95 px-1 py-3 backdrop-blur-sm">
            <button type="submit" class="btn btn-primary">Save settings</button>
            <span data-unsaved hidden class="text-xs text-amber-700">Unsaved changes</span>
        </div>
    </form>

    {{-- "Refresh now" buttons sit inside the settings form; these are what they submit. --}}
    @foreach ($leaderboardGroups as $row)
        <form id="refresh-{{ $row['group']->value }}" method="POST" action="{{ route('admin.settings.leaderboards.refresh') }}" class="hidden">
            @csrf
            <input type="hidden" name="group" value="{{ $row['group']->value }}">
        </form>
    @endforeach
@endsection
