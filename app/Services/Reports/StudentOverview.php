<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Actions\FindTopperTitles;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyQuizAnswer;
use App\Models\DailyUserStat;
use App\Models\DeviceToken;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\QuestionResponse;
use App\Models\RewardClaim;
use App\Models\SignIn;
use App\Models\Student;
use App\Models\StudentAccessToken;
use App\Models\SupportTicket;
use App\Models\TopperAward;
use App\Models\User;
use App\Models\UserQuestionState;
use App\Models\UserSubjectProgress;
use App\Models\WhatsappChat;
use App\Support\AppSettings;
use App\Support\PeriodKey;
use App\Support\TopperTitleText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything the admin student page shows, gathered in one place: who the child
 * is, the account behind them, when they were last seen and how they sign in,
 * what they have done, and what they have won.
 *
 * Read-only. Every figure comes from a table something else writes - the
 * counters on `students`, the daily rollup, the boards, the sign-in log - so
 * nothing here is computed from the full answer history except the first
 * answer, on an indexed column.
 */
final class StudentOverview
{
    /** Days of daily activity drawn as bars. */
    public const ACTIVITY_DAYS = 30;

    public function __construct(private readonly FindTopperTitles $titles) {}

    /** @return array<string, mixed> */
    public function for(Student $student): array
    {
        $student->load([
            'grade', 'school', 'subDistrict', 'district', 'state', 'examCategory',
            'account',
        ]);

        // Never null: students.user_id is required and cascades on delete.
        $account = $student->account;

        return [
            'student' => $student,
            'account' => $account,
            'siblings' => $account->students()
                ->whereKeyNot($student->id)
                ->with('grade')
                ->get(),
            'activity' => $this->activity($student, $account),
            'daily' => $this->daily($student),
            'signIns' => $this->signIns($account),
            'signInMethods' => $this->signInMethods($account),
            'tokens' => $this->tokens($account),
            'devices' => DeviceToken::query()
                ->where('user_id', $account->id)
                ->latest('last_used_at')
                ->get(),
            'certificatesEnabled' => AppSettings::certificatesEnabled(),
            'titles' => $this->titles($student),
            'awards' => TopperAward::query()
                ->where('student_id', $student->id)
                ->latest('awarded_at')
                ->limit(50)
                ->get(),
            'ranks' => $this->ranks($student),
            'badges' => $student->badges()
                ->wherePivotNotNull('earned_at')
                ->orderByPivot('earned_at', 'desc')
                ->get(),
            'questionStates' => $this->questionStates($student),
            'dailyQuiz' => $this->dailyQuiz($student),
            'rewardClaims' => RewardClaim::query()
                ->where('student_id', $student->id)
                ->with('reward')
                ->latest('id')
                ->limit(10)
                ->get(),
            'tickets' => SupportTicket::query()
                ->where('student_id', $student->id)
                ->latest('id')
                ->limit(10)
                ->get(),
            'subjects' => UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->with('subject')
                ->get(),
            'recent' => QuestionResponse::query()
                ->where('student_id', $student->id)
                ->with('question')
                ->latest('answered_at')
                ->limit(25)
                ->get(),
        ];
    }

    /**
     * When this child was last seen, every way there is to see them.
     *
     * @return array<string, mixed>
     */
    private function activity(Student $student, User $account): array
    {
        $lastSignIn = SignIn::query()
            ->where('user_id', $account->id)
            ->latest('created_at')
            ->value('created_at');

        $lastUsedToken = StudentAccessToken::query()
            ->where('student_id', $student->id)
            ->whereNotNull('last_used_at')
            ->latest('last_used_at')
            ->first();

        $whatsapp = WhatsappChat::query()
            ->where('user_id', $account->id)
            ->latest('last_inbound_at')
            ->first();

        return [
            'last_answer_at' => $student->last_active_at,
            'last_active_day' => $student->last_activity_date,
            // The log only starts with this release; before it, the account's
            // own column is all there is.
            'last_sign_in_at' => $lastSignIn !== null
                ? CarbonImmutable::parse($lastSignIn)
                : $account->last_active_at,
            'last_app_use_at' => $lastUsedToken?->last_used_at,
            'last_app_use_device' => $lastUsedToken?->clientDevice(),
            'last_whatsapp_at' => $whatsapp?->last_inbound_at,
            'whatsapp_phone' => $whatsapp?->phone,
            'first_answer_at' => QuestionResponse::query()
                ->where('student_id', $student->id)
                ->min('answered_at'),
            'days_active' => DailyUserStat::query()
                ->where('student_id', $student->id)
                ->distinct()
                ->count('stat_date'),
        ];
    }

    /**
     * The last thirty days, one entry per day, quiet days included.
     *
     * @return list<array{date: CarbonImmutable, answered: int, correct: int, points: int}>
     */
    private function daily(Student $student): array
    {
        $today = CarbonImmutable::parse(PeriodKey::day());
        $from = $today->subDays(self::ACTIVITY_DAYS - 1);

        $rows = DailyUserStat::query()
            ->where('student_id', $student->id)
            ->whereBetween('stat_date', [$from->toDateString(), $today->toDateString()])
            ->selectRaw('stat_date, sum(answered) as answered, sum(correct) as correct, sum(points) as points')
            ->groupBy('stat_date')
            ->get()
            ->keyBy(fn (DailyUserStat $row): string => $row->stat_date->toDateString());

        $days = [];

        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            $row = $rows->get($day->toDateString());
            $days[] = [
                'date' => $day,
                'answered' => (int) ($row->answered ?? 0),
                'correct' => (int) ($row->correct ?? 0),
                'points' => (int) ($row->points ?? 0),
            ];
        }

        return $days;
    }

    /** @return Collection<int, SignIn> */
    private function signIns(User $account): Collection
    {
        return SignIn::query()
            ->where('user_id', $account->id)
            ->with('student:id,name')
            ->latest('created_at')
            ->latest('id')
            ->limit(max(1, (int) config('quiz.sign_ins.shown')))
            ->get();
    }

    /**
     * How often each way in was used - "always WhatsApp" at a glance.
     *
     * @return Collection<string, int>
     */
    private function signInMethods(User $account): Collection
    {
        return SignIn::query()
            ->where('user_id', $account->id)
            ->selectRaw('method, count(*) as times')
            ->groupBy('method')
            ->orderByDesc('times')
            ->pluck('times', 'method')
            ->map(fn ($times): int => (int) $times);
    }

    /**
     * The account's live tokens - each one a device still signed in.
     *
     * @return Collection<int, StudentAccessToken>
     */
    private function tokens(User $account): Collection
    {
        return StudentAccessToken::query()
            ->where('tokenable_type', $account->getMorphClass())
            ->where('tokenable_id', $account->id)
            ->with(['student:id,name', 'pushDevice'])
            ->orderByRaw('last_used_at is null')
            ->latest('last_used_at')
            ->latest('id')
            ->limit(20)
            ->get();
    }

    /**
     * Certificates the child holds right now, worded the way the app words them.
     *
     * @return list<array{index: int, text: string, scope: string, period: string, rank: int, points: int, out_of: int}>
     */
    private function titles(Student $student): array
    {
        $titles = [];

        foreach (($this->titles)($student) as $index => $title) {
            $titles[] = [
                'index' => $index,
                'text' => TopperTitleText::text($title),
                'scope' => $title['scope'],
                'period' => $title['period'],
                'rank' => $title['rank'],
                'points' => $title['points'],
                'out_of' => $title['out_of'],
            ];
        }

        return $titles;
    }

    /**
     * Place on each main board (all subjects, all exam categories) for the
     * current period, keyed scope => period => entry.
     *
     * @return array<string, array<string, LeaderboardEntry>>
     */
    private function ranks(Student $student): array
    {
        $scopeIds = [
            RankScope::Overall->value => 0,
            RankScope::Grade->value => (int) $student->grade_id,
            RankScope::School->value => (int) $student->school_id,
            RankScope::SubDistrict->value => (int) $student->sub_district_id,
            RankScope::District->value => (int) $student->district_id,
            RankScope::State->value => (int) $student->state_id,
        ];

        $entries = LeaderboardEntry::query()
            ->where('student_id', $student->id)
            // Their own category's boards - the ones the app shows them.
            ->where('exam_category_id', ExamCategory::boardId($student->exam_category_id))
            ->where('subject_id', 0)
            ->where('grade_id', 0)
            ->where(function ($q): void {
                foreach (RankPeriod::cases() as $period) {
                    $q->orWhere(fn ($p) => $p->where('period', $period)->where('period_key', PeriodKey::for($period)));
                }
            })
            ->get();

        $ranks = [];

        foreach ($entries as $entry) {
            // Only the board for where they are now, not a school they left.
            if ($scopeIds[$entry->scope->value] === (int) $entry->scope_id) {
                $ranks[$entry->scope->value][$entry->period->value] = $entry;
            }
        }

        return $ranks;
    }

    /**
     * Where the child stands with the bank: retired, still wrong, handed out.
     *
     * @return array<string, int>
     */
    private function questionStates(Student $student): array
    {
        return UserQuestionState::query()
            ->where('student_id', $student->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /** @return array{days: int, answered: int, correct: int, points: int, last_played_at: CarbonImmutable|null} */
    private function dailyQuiz(Student $student): array
    {
        $row = DailyQuizAnswer::query()
            ->where('student_id', $student->id)
            ->selectRaw('count(distinct daily_quiz_id) as days, count(*) as answered, sum(is_correct) as correct, sum(points_awarded) as points, max(answered_at) as last_played_at')
            ->first();

        return [
            'days' => (int) ($row?->getAttribute('days') ?? 0),
            'answered' => (int) ($row?->getAttribute('answered') ?? 0),
            'correct' => (int) ($row?->getAttribute('correct') ?? 0),
            'points' => (int) ($row?->getAttribute('points') ?? 0),
            'last_played_at' => $row?->getAttribute('last_played_at') === null
                ? null
                : CarbonImmutable::parse((string) $row->getAttribute('last_played_at')),
        ];
    }
}
