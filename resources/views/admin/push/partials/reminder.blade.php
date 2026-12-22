{{-- The automatic daily quiz reminder: on/off, time and wording. --}}
<form method="POST" action="{{ route('admin.push.reminder.save') }}"
      class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
    @csrf
    @method('PUT')
    <div class="flex items-start justify-between gap-4">
        <div>
            <h2 class="font-medium text-slate-900">Daily quiz reminder</h2>
            <p class="mt-1 text-sm text-slate-500">
                Sent by itself every day to families with notifications on whose children have not finished today's
                Daily Quiz. One per family, naming the children still to play. A tap opens the Daily Quiz.
            </p>
        </div>
        <span @class([
            'shrink-0 rounded px-2 py-1 text-xs font-medium',
            'bg-emerald-100 text-emerald-800' => $reminder['enabled'],
            'bg-slate-100 text-slate-600' => ! $reminder['enabled'],
        ])>{{ $reminder['enabled'] ? 'On' : 'Off' }}</span>
    </div>

    @if ($reminder['enabled'] && ! $connected)
        <p class="rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">Nothing goes out until Firebase is connected above.</p>
    @endif

    <div class="grid items-start gap-4 sm:grid-cols-2">
        <div class="pt-6">
            <x-admin.field name="reminder_enabled" type="checkbox" label="Send it every day" :value="$reminder['enabled']" />
        </div>
        <x-admin.field name="reminder_time" type="time" label="Time (India)" :value="$reminder['time']" required
                       help="Switched on up to {{ config('quiz.push.reminder_window_minutes') }} minutes after this time, today's goes out at once." />
        <x-admin.field name="reminder_title_en" label="Title (English)" :value="$reminder['title']['en'] ?? ''" />
        <x-admin.field name="reminder_title_ml" label="Title (Malayalam)" :value="$reminder['title']['ml'] ?? ''" />
        <x-admin.field name="reminder_body_en" type="textarea" :rows="3" label="Message (English)" :value="$reminder['body']['en'] ?? ''" />
        <x-admin.field name="reminder_body_ml" type="textarea" :rows="3" label="Message (Malayalam)" :value="$reminder['body']['ml'] ?? ''" />
    </div>
    <p class="text-xs text-slate-500">
        Write <code>{{ \App\Notifications\DailyQuizReminder::NAMES }}</code> where the children's names go.
        @if ($reminder['last'])
            Last sent {{ \Illuminate\Support\Carbon::parse($reminder['last']->date)->format('j M') }},
            to {{ number_format($reminder['last']->families) }} {{ str('family')->plural($reminder['last']->families) }}.
        @endif
    </p>

    <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Save reminder
    </button>
</form>
