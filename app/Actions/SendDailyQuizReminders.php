<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Feature;
use App\Enums\UserStatus;
use App\Exceptions\NoDailyQuizException;
use App\Jobs\SendPushNotification;
use App\Models\DailyQuizAnswer;
use App\Models\DeviceToken;
use App\Models\Student;
use App\Models\User;
use App\Notifications\DailyQuizReminder;
use App\Services\Push\PushMessage;
use App\Support\AppSettings;
use App\Support\CurrentSubscription;
use App\Support\PeriodKey;
use App\Support\PushCredentials;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The evening reminder: today's daily quiz, to families with a child who has
 * not finished it.
 *
 * Safe to call every minute. It works only from the time an administrator set
 * until `quiz.push.reminder_window_minutes` later - a server that was down all
 * evening does not wake families at 11 pm - and `daily_quiz_reminders` holds
 * one row per account per day, written with the send, so nobody gets two.
 *
 * Only accounts with a phone or browser to push to. The inbox keeps just the
 * latest reminder: yesterday's quiz is closed, and a month of them would bury
 * the badges.
 */
final class SendDailyQuizReminders
{
    /** @var array<string, bool> whether a class and medium has a quiz today */
    private array $hasQuiz = [];

    /** @var list<Feature> */
    private array $freeFeatures = [];

    public function __construct(private readonly ResolveDailyQuiz $resolve) {}

    /** @return int families reminded */
    public function __invoke(): int
    {
        if (! self::isOpen()) {
            return 0;
        }

        $today = PeriodKey::day();
        $done = "daily-quiz-reminders:{$today}";

        if (Cache::has($done)) {
            return 0;
        }

        $this->hasQuiz = [];
        $this->freeFeatures = CurrentSubscription::freeFeatures();
        $reminded = 0;

        User::query()
            ->where('status', UserStatus::Active)
            ->whereHas('deviceTokens', fn (Builder $q) => $q->whereIn('platform', config('quiz.push.platforms')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('daily_quiz_reminders')
                ->whereColumn('daily_quiz_reminders.user_id', 'users.id')
                ->where('daily_quiz_reminders.date', $today))
            ->select('users.id')
            ->chunkById(max(1, (int) config('quiz.push.batch_size')), function ($users) use ($today, &$reminded): void {
                /** @var list<int> $ids */
                $ids = $users->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
                $waiting = $this->unfinished($ids, $today);

                if ($waiting !== []) {
                    $this->remind($waiting, $today);
                    $reminded += count($waiting);
                }
            }, 'users.id', 'id');

        // Everyone has been looked at: a child added later this evening, or a
        // later time set in the panel, does not start it again.
        Cache::put($done, true, now()->addDay());

        return $reminded;
    }

    /** Switched on, able to push, and inside today's window. */
    private static function isOpen(): bool
    {
        if (! AppSettings::dailyQuizReminderEnabled() || ! PushCredentials::ready()) {
            return false;
        }

        $now = CarbonImmutable::now();
        $from = $now->setTimeFromTimeString(AppSettings::dailyQuizReminderTime());

        return $now->betweenIncluded($from, $from->addMinutes((int) config('quiz.push.reminder_window_minutes')));
    }

    /**
     * The children with a daily quiz still to do, by account.
     *
     * @param  list<int>  $accountIds
     * @return array<int, list<Student>>
     */
    private function unfinished(array $accountIds, string $today): array
    {
        $students = Student::query()
            ->whereIn('user_id', $accountIds)
            ->where('status', UserStatus::Active)
            ->with(['grade', 'subscriptions.plan'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        // How much of a set each child has done today, and how long the set is.
        $progress = DailyQuizAnswer::query()
            ->join('daily_quizzes', 'daily_quizzes.id', '=', 'daily_quiz_answers.daily_quiz_id')
            ->whereIn('daily_quiz_answers.student_id', $students->pluck('id'))
            ->whereDate('daily_quizzes.date', $today)
            ->groupBy('daily_quiz_answers.student_id', 'daily_quiz_answers.daily_quiz_id')
            ->selectRaw('daily_quiz_answers.student_id, count(*) as answered,
                (select count(*) from daily_quiz_question q where q.daily_quiz_id = daily_quiz_answers.daily_quiz_id) as total')
            ->toBase()
            ->get()
            ->keyBy('student_id');

        $waiting = [];

        foreach ($students as $student) {
            $started = $progress->get($student->id);

            $unfinished = $started !== null
                ? (int) $started->answered < (int) $started->total
                : $this->hasQuiz($student);

            if ($unfinished && $this->mayPlay($student)) {
                $waiting[(int) $student->user_id][] = $student;
            }
        }

        return $waiting;
    }

    private function mayPlay(Student $student): bool
    {
        // The free features first: a query per child otherwise, for the answer
        // that is nearly always yes.
        return in_array(Feature::DailyQuiz, $this->freeFeatures, true)
            || CurrentSubscription::allows($student, Feature::DailyQuiz);
    }

    /** Builds the day's set for the class if nobody has opened it yet, as opening it would. */
    private function hasQuiz(Student $student): bool
    {
        $key = implode('|', [$student->exam_category_id, $student->grade_id, $student->medium_preference->value]);

        return $this->hasQuiz[$key] ??= (function () use ($student): bool {
            try {
                ($this->resolve)($student);

                return true;
            } catch (NoDailyQuizException) {
                return false;
            }
        })();
    }

    /** @param  array<int, list<Student>>  $waiting */
    private function remind(array $waiting, string $today): void
    {
        $now = now();
        $morph = (new User)->getMorphClass();
        $accountIds = array_keys($waiting);
        $claims = $rows = $own = [];

        foreach ($waiting as $accountId => $students) {
            $payload = DailyQuizReminder::payload(collect($students));
            $rowId = (string) Str::uuid();

            $claims[] = [
                'date' => $today,
                'user_id' => $accountId,
                'student_ids' => (string) json_encode($payload['student_ids']),
                'created_at' => $now,
            ];

            $rows[] = [
                'id' => $rowId,
                'type' => DailyQuizReminder::class,
                'notifiable_type' => $morph,
                'notifiable_id' => $accountId,
                'data' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $own[$accountId] = [
                'title' => $payload['title'],
                'body' => $payload['body'],
                'data' => PushMessage::data($payload, $rowId),
            ];
        }

        $deviceIds = DeviceToken::query()
            ->whereIn('user_id', $accountIds)
            ->whereIn('platform', config('quiz.push.platforms'))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        DB::transaction(function () use ($claims, $rows, $morph, $accountIds): void {
            // A plain insert: should another run have claimed one of these a
            // moment ago, the unique index refuses the lot, nothing is sent, and
            // the next minute picks up whoever is really left.
            DB::table('daily_quiz_reminders')->insert($claims);

            DB::table('notifications')
                ->where('type', DailyQuizReminder::class)
                ->where('notifiable_type', $morph)
                ->whereIn('notifiable_id', $accountIds)
                ->delete();

            DB::table('notifications')->insert($rows);
        });

        // Not shown after midnight, when it would be about yesterday's quiz.
        SendPushNotification::dispatch($deviceIds, [], [], accounts: $own, expiresAt: CarbonImmutable::now()->endOfDay()->getTimestamp());
    }
}
