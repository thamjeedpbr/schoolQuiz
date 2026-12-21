@extends('admin.layout')

@section('title', 'Settings')
@section('heading', 'Settings')
@section('subheading', 'Site-wide switches. Changes take effect for students straight away.')

@section('content')
    <form method="POST" action="{{ route('admin.settings.update') }}" class="max-w-3xl space-y-5">
        @csrf
        @method('PUT')

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Answers</h2>

            <x-admin.field name="show_answer_explanations" type="checkbox"
                           label="Show the explanation after a student answers"
                           :value="$showAnswerExplanations"
                           help="Off: no student sees any explanation. On: each question's explanation is shown, except on questions where “Show the explanation after answering” has been unticked." />
        </div>

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Certificates</h2>

            <x-admin.field name="certificates_enabled" type="checkbox"
                           label="Let students download ranking certificates"
                           :value="$certificatesEnabled"
                           help="On: a student in the top 10 of a board sees “Congratulations” on the home screen with their best certificate, and the leaderboard offers a certificate for their own place at any rank. Off: neither is shown in the app." />
        </div>

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-3">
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

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">WhatsApp assistant</h2>

            <x-admin.field name="whatsapp_assistant" type="checkbox"
                           label="Answer families who message our WhatsApp number"
                           :value="$whatsappAssistant"
                           help="On: a family who says “hi” gets a menu - their certificate, subscribe, open the app signed in, reset their password - with each link behind a button that works once, for two minutes. A number with no account gets the sign-up link. After paying, a family who messaged us in the last day gets a “payment received” message. Turn off QuikPair's own auto-replies and self-service menu for this number (or turn on its “API only” setting), or families get two answers." />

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

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Complete profiles</h2>

            <x-admin.field name="require_complete_profile" type="checkbox"
                           label="Make older accounts add their WhatsApp number, gender and school before they carry on"
                           :value="$requireCompleteProfile"
                           help="On: the app refuses questions, quizzes, progress and leaderboards to an account missing any of them until it is filled in. The website always asks; turn this on only once the Flutter app with the “Complete your profile” screen is what families have installed, or older app builds will be stuck." />
        </div>

        {{-- Meaningless while every account is capped at one student. --}}
        @if (config('quiz.subscription.max_students') === null)
        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Plans</h2>

            <x-admin.field name="extra_students_enabled" type="checkbox"
                           label="Let families add extra children beyond their plan"
                           :value="$extraStudentsEnabled"
                           help="Off: a family has exactly the children its plan includes. No extra-child price is shown or charged, and the extra-child fields are hidden on prices and subscriptions. Slots a family already has are kept." />
        </div>
        @endif

        <button type="submit"
                class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Save settings
        </button>
    </form>
@endsection
