<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SendPushBroadcast;
use App\Enums\Medium;
use App\Enums\PlanAudience;
use App\Enums\PushDestination;
use App\Enums\PushRepeat;
use App\Models\DeviceToken;
use App\Models\Grade;
use App\Models\PushBroadcast;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Services\Push\FcmClient;
use App\Support\AdminCategory;
use App\Support\AppSettings;
use App\Support\PushCredentials;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * System -> Push notifications.
 *
 * Connect Firebase (paste or upload the service-account JSON), then send an
 * announcement to every family, a class, a medium, those who have or have not
 * paid, or one account - now, at a set time, or again and again - with the
 * screen a tap opens. Each lands in the app's inbox and as a push on the
 * account's Android phones and browsers. The daily quiz reminder is set here too. Badges, level-ups and help-desk replies push on their own once
 * Firebase is connected.
 *
 * Administrators only (`can:manage-settings`): a message to every family is not
 * something an editor should be able to send by accident.
 */
final class PushNotificationController extends AdminController
{
    public function index(Request $request): View
    {
        $account = PushCredentials::serviceAccount();

        // ?edit=12: the form filled in with one that is still waiting.
        $editing = PushBroadcast::query()
            ->with('account')
            ->where('status', PushBroadcast::SCHEDULED)
            ->find($request->integer('edit'));

        return $this->view('push.index', [
            'connected' => $account !== null,
            'projectId' => $account['project_id'] ?? null,
            'clientEmail' => $account['client_email'] ?? null,
            'fromPanel' => PushCredentials::fromPanel(),
            'platforms' => config('quiz.push.platforms'),
            'deviceCounts' => DeviceToken::query()
                ->selectRaw('platform, count(*) as aggregate')
                ->groupBy('platform')
                ->pluck('aggregate', 'platform')
                ->map(fn ($n): int => (int) $n)
                ->all(),
            'grades' => Grade::query()->orderBy('number')->pluck('number', 'id')
                ->map(fn ($n): string => "Class {$n}")
                ->all(),
            'mediums' => collect(Medium::cases())
                ->mapWithKeys(fn (Medium $m): array => [$m->value => $m->label()])
                ->all(),
            'editing' => $editing,
            'destinations' => PushDestination::grouped(),
            'questionGroups' => $this->groupOptions($editing),
            'planAudiences' => PlanAudience::options(),
            'repeats' => PushRepeat::options(),
            'reminder' => [
                'enabled' => AppSettings::dailyQuizReminderEnabled(),
                'time' => AppSettings::dailyQuizReminderTime(),
                'title' => AppSettings::dailyQuizReminderTitle(),
                'body' => AppSettings::dailyQuizReminderBody(),
                'last' => DB::table('daily_quiz_reminders')
                    ->selectRaw('date, count(*) as families')
                    ->groupBy('date')
                    ->orderByDesc('date')
                    ->first(),
            ],
            'scheduled' => PushBroadcast::query()
                ->with(['grade', 'account', 'sender', 'questionGroup'])
                ->where('status', PushBroadcast::SCHEDULED)
                ->orderBy('scheduled_at')
                ->get(),
            'broadcasts' => PushBroadcast::query()
                ->with(['grade', 'account', 'sender', 'questionGroup'])
                ->where('status', '!=', PushBroadcast::SCHEDULED)
                ->latest('id')
                ->limit(20)
                ->get(),
            'titleMax' => (int) config('quiz.push.title_max'),
            'bodyMax' => (int) config('quiz.push.body_max'),
        ]);
    }

    public function saveCredentials(Request $request): RedirectResponse
    {
        $request->validate([
            'credentials_file' => ['nullable', 'file', 'max:32'],
            'credentials_json' => ['nullable', 'string', 'max:20000'],
        ]);

        $file = $request->file('credentials_file');
        $json = $file instanceof UploadedFile
            ? (string) file_get_contents($file->getRealPath())
            : trim((string) $request->input('credentials_json'));

        if ($json === '') {
            throw ValidationException::withMessages([
                'credentials_json' => 'Choose the service-account JSON file, or paste its contents.',
            ]);
        }

        if (PushCredentials::parse($json) === null) {
            throw ValidationException::withMessages([
                'credentials_json' => 'That is not a Firebase service-account key. In the Firebase console open Project settings → Service accounts → Generate new private key, and use the file it downloads.',
            ]);
        }

        PushCredentials::store($json, $request->user()?->id);

        $problem = app(FcmClient::class)->check();

        return $problem === null
            ? $this->done('admin.push.index', 'Firebase connected. Pushes go out from now on.')
            : redirect()->route('admin.push.index')->withErrors(['credentials_json' => 'Saved, but '.lcfirst($problem)]);
    }

    public function removeCredentials(): RedirectResponse
    {
        PushCredentials::forget();

        return $this->done('admin.push.index', PushCredentials::ready()
            ? 'Removed. The server\'s FCM_CREDENTIALS is still in use.'
            : 'Firebase disconnected. No pushes are sent; the in-app inbox carries on.');
    }

    public function check(FcmClient $fcm): RedirectResponse
    {
        $problem = $fcm->check();

        return $problem === null
            ? $this->done('admin.push.index', 'Google accepted the service account.')
            : redirect()->route('admin.push.index')->withErrors(['credentials_json' => $problem]);
    }

    public function send(Request $request, SendPushBroadcast $send): RedirectResponse
    {
        return $this->compose($request, $send);
    }

    /** Changes one that is still waiting for its time. */
    public function update(Request $request, PushBroadcast $broadcast, SendPushBroadcast $send): RedirectResponse
    {
        return $this->compose($request, $send, $broadcast);
    }

    /** Stops a scheduled one, and with it the rest of its series. */
    public function cancel(PushBroadcast $broadcast): RedirectResponse
    {
        // In one statement, so it cannot be cancelled and sent at the same moment.
        $cancelled = PushBroadcast::query()
            ->whereKey($broadcast->id)
            ->where('status', PushBroadcast::SCHEDULED)
            ->update(['status' => PushBroadcast::CANCELLED, 'finished_at' => now()]);

        return $cancelled === 1
            ? $this->done('admin.push.index', $broadcast->repeat === null ? 'Cancelled. It will not be sent.' : 'Cancelled. It will not be sent again.')
            : $this->tooLate();
    }

    public function saveReminder(Request $request): RedirectResponse
    {
        self::storeReminder($request, $request->user()?->id);

        return $this->done('admin.push.index', self::reminderStatus());
    }

    /**
     * What the reminder form holds before anything is typed. The AI connector's
     * partial edit starts from it.
     *
     * @return array<string, mixed>
     */
    public static function reminderForm(): array
    {
        $title = AppSettings::dailyQuizReminderTitle();
        $body = AppSettings::dailyQuizReminderBody();

        return [
            'reminder_enabled' => AppSettings::dailyQuizReminderEnabled(),
            'reminder_time' => AppSettings::dailyQuizReminderTime(),
            'reminder_title_en' => $title['en'] ?? null,
            'reminder_title_ml' => $title['ml'] ?? null,
            'reminder_body_en' => $body['en'] ?? null,
            'reminder_body_ml' => $body['ml'] ?? null,
        ];
    }

    /** Validates and saves the whole reminder form, for the panel and the AI connector. */
    public static function storeReminder(Request $request, ?int $by): void
    {
        $titleMax = (int) config('quiz.push.title_max');
        $bodyMax = (int) config('quiz.push.body_max');
        $earliest = (string) config('quiz.push.reminder_earliest');
        $latest = (string) config('quiz.push.reminder_latest');

        $data = $request->validate([
            'reminder_enabled' => ['required', 'boolean'],
            'reminder_time' => ['required', 'date_format:H:i', "after_or_equal:{$earliest}", "before_or_equal:{$latest}"],
            'reminder_title_en' => ['nullable', 'string', "max:{$titleMax}", 'required_without:reminder_title_ml'],
            'reminder_title_ml' => ['nullable', 'string', "max:{$titleMax}"],
            'reminder_body_en' => ['nullable', 'string', "max:{$bodyMax}", 'required_without:reminder_body_ml'],
            'reminder_body_ml' => ['nullable', 'string', "max:{$bodyMax}"],
        ], [
            'reminder_time.after_or_equal' => "Choose a time between {$earliest} and {$latest}.",
            'reminder_time.before_or_equal' => "Choose a time between {$earliest} and {$latest}.",
            'reminder_title_en.required_without' => 'Write a title in English, Malayalam or both.',
            'reminder_body_en.required_without' => 'Write the message in English, Malayalam or both.',
        ]);

        $text = fn (string $field): array => array_filter([
            'en' => $data["{$field}_en"] ?? null,
            'ml' => $data["{$field}_ml"] ?? null,
        ]);

        AppSettings::set(AppSettings::DAILY_QUIZ_REMINDER, (bool) $data['reminder_enabled'], $by);
        AppSettings::set(AppSettings::DAILY_QUIZ_REMINDER_TIME, $data['reminder_time'], $by);
        AppSettings::set(AppSettings::DAILY_QUIZ_REMINDER_TITLE, $text('reminder_title'), $by);
        AppSettings::set(AppSettings::DAILY_QUIZ_REMINDER_BODY, $text('reminder_body'), $by);
    }

    /** What the saved reminder will do from now on. */
    public static function reminderStatus(): string
    {
        return match (true) {
            ! AppSettings::dailyQuizReminderEnabled() => 'Saved. The daily quiz reminder is off.',
            ! PushCredentials::ready() => 'Saved, but Firebase is not connected, so no reminder goes out yet.',
            default => 'Saved. The daily quiz reminder goes out every day at '
                .CarbonImmutable::parse(AppSettings::dailyQuizReminderTime())->format('g:i a').'.',
        };
    }

    private function compose(Request $request, SendPushBroadcast $send, ?PushBroadcast $replacing = null): RedirectResponse
    {
        $titleMax = (int) config('quiz.push.title_max');
        $bodyMax = (int) config('quiz.push.body_max');

        $data = $request->validate([
            'title_en' => ['nullable', 'string', "max:{$titleMax}", 'required_without:title_ml'],
            'title_ml' => ['nullable', 'string', "max:{$titleMax}"],
            'body_en' => ['nullable', 'string', "max:{$bodyMax}", 'required_without:body_ml'],
            'body_ml' => ['nullable', 'string', "max:{$bodyMax}"],
            'destination' => ['nullable', Rule::enum(PushDestination::class)],
            'question_group_id' => ['nullable', 'integer', 'required_if:destination,'.PushDestination::QuestionGroup->value],
            'audience' => ['required', Rule::in(['everyone', 'account'])],
            'grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')],
            'medium' => ['nullable', Rule::enum(Medium::class)],
            'plan_audience' => ['nullable', Rule::enum(PlanAudience::class)],
            'account' => ['nullable', 'string', 'max:255', 'required_if:audience,account'],
            'when' => ['nullable', Rule::in(['now', 'later'])],
            'scheduled_at' => ['nullable', 'required_if:when,later', 'date_format:Y-m-d\TH:i'],
            'repeat' => ['nullable', Rule::enum(PushRepeat::class)],
            'repeat_until' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'title_en.required_without' => 'Write a title in English, Malayalam or both.',
            'body_en.required_without' => 'Write the message in English, Malayalam or both.',
            'question_group_id.required_if' => 'Choose the question group it opens.',
            'account.required_if' => 'Give the email or phone number of the account to send to.',
            'scheduled_at.required_if' => 'Choose the date and time to send it.',
        ]);

        $account = null;

        if ($data['audience'] === 'account') {
            $account = User::findByLogin((string) $data['account'])
                ?? throw ValidationException::withMessages(['account' => 'No account has that email or phone number.']);
        }

        $destination = PushDestination::from($data['destination'] ?? PushDestination::Notifications->value);
        $repeat = isset($data['repeat']) ? PushRepeat::from($data['repeat']) : null;
        $until = isset($data['repeat_until']) ? CarbonImmutable::parse($data['repeat_until']) : null;
        $at = null;

        if (($data['when'] ?? 'now') === 'later') {
            $at = CarbonImmutable::parse((string) $data['scheduled_at']);

            if ($at->isPast()) {
                throw ValidationException::withMessages(['scheduled_at' => 'That time has already passed.']);
            }

            if ($repeat !== null && $until !== null && $until->endOfDay()->lessThan($at)) {
                throw ValidationException::withMessages(['repeat_until' => 'The last day is before the first one.']);
            }
        }

        if ($destination === PushDestination::QuestionGroup) {
            $this->assertGroupOpens((int) $data['question_group_id'], $at ?? CarbonImmutable::now(), $account);
        }

        $arguments = [
            ['ml' => $data['title_ml'] ?? null, 'en' => $data['title_en'] ?? null],
            ['ml' => $data['body_ml'] ?? null, 'en' => $data['body_en'] ?? null],
            $request->user(),
            isset($data['grade_id']) ? (int) $data['grade_id'] : null,
            isset($data['medium']) ? Medium::from($data['medium']) : null,
            $account,
            $destination,
            isset($data['question_group_id']) ? (int) $data['question_group_id'] : null,
            isset($data['plan_audience']) ? PlanAudience::from($data['plan_audience']) : null,
            $at,
            $repeat,
            $until,
        ];

        // Edited under a lock, so the scheduler cannot send the old text while
        // the new one is being saved.
        $broadcast = $replacing === null
            ? $send(...$arguments)
            : DB::transaction(function () use ($send, $arguments, $replacing): ?PushBroadcast {
                $waiting = PushBroadcast::query()->lockForUpdate()->find($replacing->id);

                return $waiting?->status === PushBroadcast::SCHEDULED ? $send(...$arguments, replacing: $waiting) : null;
            });

        if ($broadcast === null) {
            return $this->tooLate();
        }

        $note = PushCredentials::ready()
            ? ''
            : ' Firebase is not connected, so it goes to the in-app inbox only.';

        return $this->done('admin.push.index', match ($broadcast->status) {
            PushBroadcast::SENT => "Sent to {$broadcast->accounts} ".str('account')->plural($broadcast->accounts).'.'.$note,
            PushBroadcast::SCHEDULED => 'Scheduled for '.$broadcast->scheduled_at?->format('j M Y, g:i a').'.'.$note,
            default => 'Queued. It goes out as the queue worker reaches it.'.$note,
        });
    }

    /** A set nobody can open would be a tap that leads nowhere. */
    private function assertGroupOpens(int $groupId, CarbonImmutable $at, ?User $account): void
    {
        $group = QuestionGroup::query()->withCount('questions')->find($groupId);

        $problem = match (true) {
            $group === null => 'That question group no longer exists.',
            $group->questions_count === 0 => 'That question group has no questions in it yet.',
            ! $group->isLive($at) => 'That question group is not live at the time this is sent. Check that it is active, and its dates.',
            $account !== null && ! $account->students()->whoMayOpen($group)->exists() => 'No child on that account can open this question group: check its class, medium and exam category.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['question_group_id' => $problem]);
        }
    }

    private function tooLate(): RedirectResponse
    {
        return redirect()->route('admin.push.index')
            ->withErrors(['broadcast' => 'Too late: it has already been sent or cancelled.']);
    }

    /**
     * The sets a notification can open: this category's, running or still to
     * come. One already chosen stays in the list whatever became of it.
     *
     * @return array<int, string>
     */
    private function groupOptions(?PushBroadcast $editing): array
    {
        return QuestionGroup::query()
            ->with('grade')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q
                    ->inExamCategory(AdminCategory::id())
                    ->where('is_active', true)
                    ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now())))
                ->when($editing?->destination_id !== null, fn (Builder $q) => $q->orWhere('id', $editing?->destination_id)))
            ->latest('id')
            ->limit(200)
            ->get()
            ->mapWithKeys(fn (QuestionGroup $g): array => [$g->id => implode(' · ', array_filter([
                $g->name,
                $g->medium->label(),
                $g->grade !== null ? "Class {$g->grade->number} and up" : 'Any class',
                $g->starts_at?->isFuture() ? 'from '.$g->starts_at->format('j M') : null,
            ]))])
            ->all();
    }
}
