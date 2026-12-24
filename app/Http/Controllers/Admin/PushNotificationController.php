<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CancelPushBroadcast;
use App\Actions\ComposePushBroadcast;
use App\Actions\SendScheduledPushNow;
use App\Enums\Medium;
use App\Enums\PlanAudience;
use App\Enums\PushDestination;
use App\Enums\PushRepeat;
use App\Models\DeviceToken;
use App\Models\Grade;
use App\Models\PushBroadcast;
use App\Models\PushTemplate;
use App\Models\User;
use App\Services\Push\FcmClient;
use App\Services\Push\PushAudience;
use App\Support\AppSettings;
use App\Support\PushCredentials;
use App\Support\QuestionGroupOptions;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * System -> Push notifications.
 *
 * One tab each for sending an announcement now, scheduling one (and sending a
 * waiting one early), the daily quiz reminder, saved templates, what was sent,
 * and the Firebase connection. An announcement goes to every family, a class, a
 * medium, those who have or have not paid, or one account, and names the screen
 * a tap opens. Badges, level-ups and help-desk replies push on their own once
 * Firebase is connected.
 *
 * Sending, scheduling and templates go through Actions the AI connector's tools
 * use too.
 *
 * Administrators only (`can:manage-settings`): a message to every family is not
 * something an editor should be able to send by accident.
 */
final class PushNotificationController extends AdminController
{
    /** Tab => label, in the order they show. */
    public const TABS = [
        'send' => 'Send now',
        'scheduled' => 'Scheduled',
        'reminder' => 'Daily quiz reminder',
        'templates' => 'Templates',
        'sent' => 'Sent',
        'connection' => 'Connection',
    ];

    public function index(Request $request): View
    {
        // ?edit=12: the form filled in with one that is still waiting.
        $editing = PushBroadcast::query()
            ->with('account')
            ->where('status', PushBroadcast::SCHEDULED)
            ->find($request->integer('edit'));

        $tab = $editing !== null ? 'scheduled' : (string) $request->query('tab');
        $tab = isset(self::TABS[$tab]) ? $tab : 'send';

        return $this->view('push.index', [
            'tab' => $tab,
            'tabs' => self::TABS,
            'connected' => PushCredentials::ready(),
            'scheduledCount' => PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->count(),
            ...match ($tab) {
                'send' => $this->composeData($request),
                'scheduled' => [
                    ...$this->composeData($request, $editing),
                    'scheduled' => PushBroadcast::query()
                        ->with(['grade', 'account', 'sender', 'questionGroup'])
                        ->where('status', PushBroadcast::SCHEDULED)
                        ->orderBy('scheduled_at')
                        ->get(),
                ],
                'reminder' => ['reminder' => [
                    'enabled' => AppSettings::dailyQuizReminderEnabled(),
                    'time' => AppSettings::dailyQuizReminderTime(),
                    'title' => AppSettings::dailyQuizReminderTitle(),
                    'body' => AppSettings::dailyQuizReminderBody(),
                    'last' => DB::table('daily_quiz_reminders')
                        ->selectRaw('date, count(*) as families')
                        ->groupBy('date')
                        ->orderByDesc('date')
                        ->first(),
                ]],
                'templates' => ['templates' => PushTemplate::query()->byMoment()->get()],
                'sent' => ['broadcasts' => PushBroadcast::query()
                    ->with(['grade', 'account', 'sender', 'questionGroup'])
                    ->where('status', '!=', PushBroadcast::SCHEDULED)
                    ->latest('id')
                    ->paginate(20)
                    ->withQueryString()],
                default => $this->connectionData(),
            },
        ]);
    }

    /** @return array<string, mixed> what the compose form offers */
    private function composeData(Request $request, ?PushBroadcast $editing = null): array
    {
        $templates = PushTemplate::query()->active()->byMoment()->get();

        return [
            'editing' => $editing,
            // ?template=5: "Use" on the Templates tab.
            'template' => $editing === null ? $templates->find($request->integer('template')) : null,
            'templates' => $templates,
            'grades' => Grade::query()->orderBy('number')->pluck('number', 'id')
                ->map(fn ($n): string => "Class {$n}")
                ->all(),
            'mediums' => collect(Medium::cases())
                ->mapWithKeys(fn (Medium $m): array => [$m->value => $m->label()])
                ->all(),
            'destinations' => PushDestination::grouped(),
            'questionGroups' => QuestionGroupOptions::list($editing?->destination_id),
            'planAudiences' => PlanAudience::options(),
            'repeats' => PushRepeat::options(),
            'titleMax' => (int) config('quiz.push.title_max'),
            'bodyMax' => (int) config('quiz.push.body_max'),
        ];
    }

    /** @return array<string, mixed> */
    private function connectionData(): array
    {
        $account = PushCredentials::serviceAccount();

        return [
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
        ];
    }

    public function saveCredentials(Request $request): RedirectResponse
    {
        return $this->on('connection', function () use ($request): RedirectResponse {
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
                ? $this->doneOn('connection', 'Firebase connected. Pushes go out from now on.')
                : $this->problemOn('connection', 'credentials_json', 'Saved, but '.lcfirst($problem));
        });
    }

    public function removeCredentials(): RedirectResponse
    {
        PushCredentials::forget();

        return $this->doneOn('connection', PushCredentials::ready()
            ? 'Removed. The server\'s FCM_CREDENTIALS is still in use.'
            : 'Firebase disconnected. No pushes are sent; the in-app inbox carries on.');
    }

    public function check(FcmClient $fcm): RedirectResponse
    {
        $problem = $fcm->check();

        return $problem === null
            ? $this->doneOn('connection', 'Google accepted the service account.')
            : $this->problemOn('connection', 'credentials_json', $problem);
    }

    /** Sends a new one, or schedules it: the two tabs post the same form. */
    public function send(Request $request, ComposePushBroadcast $compose): RedirectResponse
    {
        $tab = $request->input('when') === 'later' ? 'scheduled' : 'send';

        return $this->on($tab, function () use ($request, $compose, $tab): RedirectResponse {
            $broadcast = $compose($request->all(), $this->admin($request));

            return $broadcast->wasRecentlyCreated
                ? $this->doneOn($tab, $this->outcome($broadcast))
                : $this->problemOn($tab, 'broadcast', $this->alreadyMade($broadcast));
        });
    }

    /** Changes one that is still waiting for its time. */
    public function update(Request $request, PushBroadcast $broadcast, ComposePushBroadcast $compose): RedirectResponse
    {
        return $this->on('scheduled', fn (): RedirectResponse => $this->doneOn(
            'scheduled',
            $this->outcome($compose($request->all(), $this->admin($request), $broadcast)),
        ), ['edit' => $broadcast->id]);
    }

    /** Sends one that is waiting, without waiting. */
    public function sendNow(Request $request, PushBroadcast $broadcast, SendScheduledPushNow $send): RedirectResponse
    {
        return $this->on('scheduled', function () use ($request, $broadcast, $send): RedirectResponse {
            $sent = $send($broadcast, $this->admin($request));
            $kept = $sent->id !== $broadcast->id;

            return $this->doneOn('scheduled', $this->outcome($sent).($kept ? ' Its schedule stays as it was.' : ''));
        });
    }

    /** Stops a scheduled one, and with it the rest of its series. */
    public function cancel(PushBroadcast $broadcast, CancelPushBroadcast $cancel): RedirectResponse
    {
        return $this->on('scheduled', fn (): RedirectResponse => $this->doneOn(
            'scheduled',
            $cancel($broadcast)->repeat === null ? 'Cancelled. It will not be sent.' : 'Cancelled. It will not be sent again.',
        ));
    }

    public function saveReminder(Request $request): RedirectResponse
    {
        return $this->on('reminder', function () use ($request): RedirectResponse {
            self::storeReminder($request, $request->user()?->id);

            return $this->doneOn('reminder', self::reminderStatus());
        });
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

    /**
     * Runs an action whose mistakes are shown on the tab it was made from, with
     * what was typed still there.
     *
     * @param  Closure(): RedirectResponse  $action
     * @param  array<string, int>  $query
     */
    private function on(string $tab, Closure $action, array $query = []): RedirectResponse
    {
        try {
            return $action();
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('admin.push.index', ['tab' => $tab, ...$query]));
        }
    }

    private function doneOn(string $tab, string $message): RedirectResponse
    {
        return $this->done('admin.push.index', $message, ['tab' => $tab]);
    }

    private function problemOn(string $tab, string $field, string $message): RedirectResponse
    {
        return redirect()->route('admin.push.index', ['tab' => $tab])->withErrors([$field => $message]);
    }

    private function admin(Request $request): User
    {
        return $request->user() ?? abort(401);
    }

    /** What the administrator is told: where it is, and how many it reaches. */
    private function outcome(PushBroadcast $broadcast): string
    {
        $note = PushCredentials::ready()
            ? ''
            : ' Firebase is not connected, so it goes to the in-app inbox only.';

        if ($broadcast->status === PushBroadcast::SCHEDULED) {
            return 'Scheduled for '.$broadcast->scheduled_at?->format('j M Y, g:i a').'.'.$note;
        }

        $reach = PushAudience::reach($broadcast);

        return "On its way to {$reach['families']} ".str('family')->plural($reach['families'])
            ." ({$reach['devices']} ".($reach['devices'] === 1 ? 'phone or browser' : 'phones and browsers').').'.$note;
    }

    private function alreadyMade(PushBroadcast $broadcast): string
    {
        $what = $broadcast->status === PushBroadcast::SCHEDULED ? 'scheduled' : 'sent';

        return "You {$what} exactly this a moment ago, so it was not {$what} twice. To do it once more, wait "
            .config('quiz.push.repeat_guard_minutes').' minutes or change the wording.';
    }
}
