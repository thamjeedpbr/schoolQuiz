<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\FindTopperTitles;
use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Http\Resources\LeaderboardEntryResource;
use App\Http\Resources\StudentSummaryResource;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\Student;
use App\Models\TopperAward;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\AppSettings;
use App\Support\CurrentStudent;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * Rankings across seven scopes - overall, subject, class, school, sub-district,
 * district and state - for five periods: daily, weekly, monthly, yearly, all-time.
 *
 * Boards are materialised, not computed on request. A student with no school is
 * absent from school boards rather than ranked first in a phantom one.
 *
 * @group Leaderboards
 */
final class LeaderboardController extends BaseController
{
    private const STUDENT_RELATIONS = ['student.grade', 'student.school', 'student.examCategory'];

    public function __construct(private readonly LeaderboardRefresher $refresher) {}

    /**
     * One board. Scope decides who a student is ranked against; subject and
     * class are filters that combine with any scope.
     *
     * Always the student's own exam category's board. `exam_category_id` is
     * still accepted from older apps and ignored: which category a child is
     * ranked in comes from their token, never from the query string.
     *
     * The scope id defaults to the caller's own school, district and so on, so the
     * app can ask for "my school this month" without knowing any ids.
     *
     * Only the top `quiz.ranking.board_size` places are ever listed, and there is no
     * second page: `page` is ignored, `per_page` can only ask for fewer, and
     * `meta.last_page` is always 1. A caller further down the board gets their own place in
     * `meta.me` (same shape as a row) to show beneath the list; inside the top
     * places it is null and their row carries `is_me` instead, as it is when
     * they are not on the board at all. `meta.out_of` counts the whole board.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'scope' => ['nullable', Rule::enum(RankScope::class)],
            'period' => ['nullable', Rule::enum(RankPeriod::class)],
            'scope_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
            'exam_category_id' => ['nullable', 'integer'],
            'grade_id' => ['nullable', 'integer'],
            // Fewer places for a preview (the home screen's top three), never more.
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $student = CurrentStudent::from($request);
        $scope = RankScope::tryFrom((string) $request->string('scope')) ?? RankScope::Overall;
        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::Weekly;

        $scopeId = $request->integer('scope_id') ?: $this->scopeIdFor($student, $scope);

        if ($scope !== RankScope::Overall && $scopeId === 0) {
            // e.g. a school board for a student who never picked a school.
            return $this->fail(
                'You are not part of a '.strtolower($scope->label()).' board yet.',
                404,
                errorCode: 'SCOPE_NOT_AVAILABLE',
            );
        }

        $periodKey = PeriodKey::for($period);
        $size = min($request->integer('per_page') ?: self::boardSize(), self::boardSize());

        // Always the student's own category's board - never the query string's.
        $categoryId = ExamCategory::boardId($student->exam_category_id);

        $board = fn () => LeaderboardEntry::query()->board(
            $scope, $period, $periodKey, $scopeId,
            $categoryId,
            $request->integer('subject_id'),
            // Class boards are not built; `grade_id` is accepted from older apps and ignored.
            0,
        );

        $entries = $board()
            ->with(self::STUDENT_RELATIONS)
            ->orderBy('rank')
            ->orderBy('student_id')
            ->limit($size)
            ->get();

        // Their own place, only when it is not already among the rows listed.
        $me = $entries->contains('student_id', $student->id) ? null : $board()
            ->where('student_id', $student->id)
            ->with(self::STUDENT_RELATIONS)
            ->first();

        // One page, however long the board: an older client asking for page 2
        // must not be handed rank eleven onwards.
        $page = new LengthAwarePaginator($entries, $entries->count(), $size, 1);

        return $this->paginated($page, LeaderboardEntryResource::class, meta: [
            'out_of' => $board()->count(),
            'me' => $me === null ? null : new LeaderboardEntryResource($me),
            ...$this->freshness($period, $request->integer('subject_id'), $categoryId),
        ]);
    }

    /**
     * The student's standing in EVERY scope for a period, in one call - so the
     * profile screen is one request rather than six.
     */
    public function myRank(Request $request): JsonResponse
    {
        $request->validate([
            'period' => ['nullable', Rule::enum(RankPeriod::class)],
            // One board instead of seven. The home screen shows a single number
            // and was paying for all of them: every scope costs an entry lookup
            // AND a count of the board it sits on, so the unfiltered call is
            // fourteen queries to answer a question about one.
            'scope' => ['nullable', Rule::enum(RankScope::class)],
            'subject_id' => ['nullable', 'integer'],
            'exam_category_id' => ['nullable', 'integer'],
        ]);

        $student = CurrentStudent::from($request);
        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::Weekly;
        $periodKey = PeriodKey::for($period);
        $subjectId = $request->integer('subject_id');
        // Their own category's boards, whatever the query string asks for.
        $examCategoryId = ExamCategory::boardId($student->exam_category_id);

        $ranks = [];

        // Absent means every scope, so an existing client sees no change.
        $only = RankScope::tryFrom((string) $request->string('scope'));
        $scopes = $only === null ? RankScope::cases() : [$only];

        foreach ($scopes as $scope) {
            $scopeId = $this->scopeIdFor($student, $scope);

            if ($scope !== RankScope::Overall && $scopeId === 0) {
                $ranks[$scope->value] = null;   // not part of this board

                continue;
            }

            $entry = LeaderboardEntry::query()
                ->board($scope, $period, $periodKey, $scopeId, $examCategoryId, $subjectId)
                ->where('student_id', $student->id)
                ->first();

            $ranks[$scope->value] = $entry === null ? null : [
                'rank' => $entry->rank,
                'points' => $entry->points,
                'accuracy' => (float) $entry->accuracy,
                'out_of' => LeaderboardEntry::query()
                    ->board($scope, $period, $periodKey, $scopeId, $examCategoryId, $subjectId)
                    ->count(),
            ];
        }

        return $this->ok([
            'period' => $period->value,
            'period_key' => $periodKey,
            'subject_id' => $subjectId,
            'exam_category_id' => $examCategoryId,
            ...$this->freshness($period, $subjectId, $examCategoryId),
            'ranks' => $ranks,
        ]);
    }

    /**
     * Every live board the student is in the top ten of right now, best first - what the
     * home screen's congratulations and the certificate are drawn from.
     *
     * An empty `titles` list is the normal answer. The place is plain text (a
     * school or district name); the app words the title and draws the
     * certificate itself - nothing here decides how it looks.
     */
    public function topRanks(Request $request, FindTopperTitles $titles): JsonResponse
    {
        $student = CurrentStudent::from($request);
        // Switched off under System -> Settings: nothing to congratulate.
        $enabled = AppSettings::certificatesEnabled();

        return $this->ok([
            'student' => [
                'name' => $student->name,
                'grade' => $student->grade?->number,
                'school' => $student->schoolLabel(),
            ],
            'certificates_enabled' => $enabled,
            'titles' => $enabled ? $titles($student) : [],
        ]);
    }

    /**
     * The certificate for the student's own place on one board - the
     * leaderboard's "get your certificate", for every place on the board
     * unless an admin set a rank limit under System -> Settings.
     *
     * Same board as `GET /leaderboards` with the same scope, period and exam
     * category. `title` is null when the student is below that limit, not on
     * that board (or it is too small to count), and always null while
     * certificates are switched off.
     */
    public function certificate(Request $request, FindTopperTitles $titles): JsonResponse
    {
        $request->validate([
            'scope' => ['nullable', Rule::enum(RankScope::class)],
            'period' => ['nullable', Rule::enum(RankPeriod::class)],
            'exam_category_id' => ['nullable', 'integer'],
        ]);

        $student = CurrentStudent::from($request);
        $enabled = AppSettings::certificatesEnabled();
        $scope = RankScope::tryFrom((string) $request->string('scope')) ?? RankScope::Overall;
        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::Weekly;

        return $this->ok([
            'certificates_enabled' => $enabled,
            'title' => $enabled
                ? $titles->forBoard($student, $scope, $period)
                : null,
        ]);
    }

    /** Archived winners of closed periods - permanent, unlike the live boards. */
    public function toppers(Request $request): JsonResponse
    {
        $request->validate([
            'scope' => ['nullable', Rule::enum(RankScope::class)],
            'period' => ['nullable', Rule::enum(RankPeriod::class)],
            'period_key' => ['nullable', 'string', 'max:12'],
            'scope_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
            'exam_category_id' => ['nullable', 'integer'],
        ]);

        $student = CurrentStudent::from($request);
        $scope = RankScope::tryFrom((string) $request->string('scope')) ?? RankScope::Overall;
        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::Monthly;

        $toppers = TopperAward::query()
            ->where('scope', $scope)
            ->where('scope_id', $request->integer('scope_id') ?: $this->scopeIdFor($student, $scope))
            ->where('period', $period)
            ->where('subject_id', $request->integer('subject_id'))
            ->where('exam_category_id', ExamCategory::boardId($student->exam_category_id))
            ->when(
                $request->filled('period_key'),
                fn ($q) => $q->where('period_key', $request->string('period_key')),
                fn ($q) => $q->where('period_key', $this->lastClosedKey($period)),
            )
            ->with(['student.grade', 'student.school', 'student.examCategory'])
            ->orderBy('rank')
            ->orderBy('student_id')
            ->limit(min((int) config('quiz.ranking.topper_count'), self::boardSize()))
            ->get();

        return $this->ok([
            'scope' => $scope->value,
            'period' => $period->value,
            'toppers' => $toppers->map(fn (TopperAward $award): array => [
                'rank' => $award->rank,
                'points' => $award->points,
                'period_key' => $award->period_key,
                'student' => new StudentSummaryResource($award->student),
            ]),
        ]);
    }

    /** The most places any board lists. */
    private static function boardSize(): int
    {
        return max(1, (int) config('quiz.ranking.board_size'));
    }

    /**
     * When the board's numbers are as of, and when they next change - for the
     * app's "Updated 5 minutes ago". Boards are rebuilt in batches on intervals
     * set in the panel, so a rank is never more current than `updated_at`.
     * Null `updated_at`: not rebuilt yet. Null `next_update_at`: due now.
     *
     * @return array{updated_at: ?string, next_update_at: ?string}
     */
    private function freshness(RankPeriod $period, int $subjectId, int $examCategoryId): array
    {
        $group = LeaderboardRefreshGroup::forBoard($period, $subjectId, $examCategoryId);

        return [
            'updated_at' => $this->refresher->updatedAt($group)?->toIso8601String(),
            'next_update_at' => $this->refresher->nextUpdateAt($group)?->toIso8601String(),
        ];
    }

    /** Which school, district and so on this student belongs to for a given scope. */
    private function scopeIdFor(Student $student, RankScope $scope): int
    {
        return match ($scope) {
            RankScope::Overall => 0,
            // A category without classes (PSC, CAT) has no class board.
            RankScope::Grade => ExamCategory::usesGrades($student->exam_category_id) ? (int) $student->grade_id : 0,
            RankScope::School => (int) $student->school_id,
            RankScope::SubDistrict => (int) $student->sub_district_id,
            RankScope::District => (int) $student->district_id,
            RankScope::State => (int) $student->state_id,
        };
    }

    /** The most recent period that has actually finished. */
    private function lastClosedKey(RankPeriod $period): string
    {
        $now = CarbonImmutable::now();

        return PeriodKey::for($period, match ($period) {
            RankPeriod::Daily => $now->subDay(),
            RankPeriod::Weekly => $now->subWeek(),
            RankPeriod::Monthly => $now->subMonth(),
            RankPeriod::Yearly => $now->subYear(),
            RankPeriod::AllTime => $now,
        });
    }
}
