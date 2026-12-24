<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\ExamCategory;
use App\Models\LeaderboardEntry;
use App\Models\Student;
use App\Support\AppSettings;
use App\Support\PeriodKey;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every live board this student is in the top places of right now - "today's
 * topper in my school", "4th in Kozhikode this month" - best first. How far
 * down each kind of board goes is the admin's choice
 * (AppSettings::homeCertificateRank(), 10 for all of them by default).
 *
 * Read from the materialised boards, never computed per request, and only the
 * main boards (all subjects, all exam categories, all classes): a certificate
 * for "top of the Tuesday English board" is a certificate for nothing.
 *
 * Only the CURRENT period of each kind counts, read through PeriodKey, so last
 * week's win stops showing on Monday - closed periods live on in topper_awards.
 * A board must hold `quiz.ranking.title_min_board` students or more: being
 * first of one is not winning anything, and neither is a place with no points. Ties keep the shared rank RANK() gave.
 *
 * Best = first places before every other place, then widest scope, then
 * longest period, then the better place. The order is a display choice for the
 * home screen and nothing else.
 */
final class FindTopperTitles
{
    /** Widest first. */
    private const SCOPE_ORDER = [
        RankScope::Overall, RankScope::State, RankScope::District,
        RankScope::SubDistrict, RankScope::School, RankScope::Grade,
    ];

    /** Longest first. */
    private const PERIOD_ORDER = [
        RankPeriod::AllTime, RankPeriod::Yearly, RankPeriod::Monthly,
        RankPeriod::Weekly, RankPeriod::Daily,
    ];

    /**
     * @return list<array{scope: string, scope_id: int, place: string|null, period: string, period_key: string, rank: int, points: int, out_of: int, as_of: string|null}>
     */
    public function __invoke(Student $student): array
    {
        $student->loadMissing(['grade', 'school', 'subDistrict', 'district', 'state']);

        $scopeIds = [];

        foreach (RankScope::cases() as $scope) {
            $id = $this->scopeIdFor($student, $scope);

            // Not part of this scope - there is no board for them to top.
            if ($scope === RankScope::Overall || $id !== 0) {
                $scopeIds[$scope->value] = $id;
            }
        }

        $entries = LeaderboardEntry::query()
            ->where('student_id', $student->id)
            // Nothing right is nothing won, however few others played.
            ->where('points', '>', 0)
            ->where(function (Builder $q): void {
                foreach (RankScope::cases() as $scope) {
                    $q->orWhere(fn (Builder $s) => $s
                        ->where('scope', $scope)
                        ->where('rank', '<=', AppSettings::homeCertificateRank($scope)));
                }
            })
            // Their own category's boards: those are the ones they are ranked on.
            ->where('exam_category_id', ExamCategory::boardId($student->exam_category_id))
            ->where('subject_id', 0)
            ->where('grade_id', 0)
            ->where(function (Builder $q): void {
                foreach (RankPeriod::cases() as $period) {
                    $q->orWhere(fn (Builder $p) => $p
                        ->where('period', $period)
                        ->where('period_key', PeriodKey::for($period)));
                }
            })
            ->get()
            // The board for the school they are in NOW: an entry for a school they
            // left earlier this week is not something to print their new school on.
            ->filter(fn (LeaderboardEntry $e): bool => ($scopeIds[$e->scope->value] ?? null) === (int) $e->scope_id);

        $titles = [];

        foreach ($entries as $entry) {
            $title = $this->titleFor($student, $entry);

            if ($title !== null) {
                $titles[] = $title;
            }
        }

        usort($titles, fn (array $a, array $b): int => [
            $a['rank'] === 1 ? 0 : 1,
            $this->position(self::SCOPE_ORDER, $a['scope']),
            $this->position(self::PERIOD_ORDER, $a['period']),
            $a['rank'],
        ] <=> [
            $b['rank'] === 1 ? 0 : 1,
            $this->position(self::SCOPE_ORDER, $b['scope']),
            $this->position(self::PERIOD_ORDER, $b['period']),
            $b['rank'],
        ]);

        return $titles;
    }

    /**
     * The certificate for the student's place on ONE live board - the
     * leaderboard screen's "get your certificate". How far down the board it
     * goes is the admin's choice (AppSettings::certificateRankLimit(), no limit
     * by default). Null when they are below that limit, not on that board, or
     * it holds fewer than `quiz.ranking.title_min_board` students.
     *
     * The board is the one the leaderboard shows: scope and period, filtered
     * by exam category (0 = every category), never by subject or class.
     *
     * @return array{scope: string, scope_id: int, place: string|null, period: string, period_key: string, rank: int, points: int, out_of: int, as_of: string|null}|null
     */
    public function forBoard(Student $student, RankScope $scope, RankPeriod $period): ?array
    {
        $student->loadMissing(['grade', 'school', 'subDistrict', 'district', 'state']);

        $scopeId = $this->scopeIdFor($student, $scope);

        if ($scope !== RankScope::Overall && $scopeId === 0) {
            return null;
        }

        $entry = LeaderboardEntry::query()
            ->board($scope, $period, PeriodKey::for($period), $scopeId, ExamCategory::boardId($student->exam_category_id))
            ->where('student_id', $student->id)
            ->where('points', '>', 0)
            ->when(AppSettings::certificateRankLimit(), fn (Builder $q, int $limit) => $q->where('rank', '<=', $limit))
            ->first();

        return $entry === null ? null : $this->titleFor($student, $entry);
    }

    /**
     * @return array{scope: string, scope_id: int, place: string|null, period: string, period_key: string, rank: int, points: int, out_of: int, as_of: string|null}|null
     */
    private function titleFor(Student $student, LeaderboardEntry $entry): ?array
    {
        $outOf = LeaderboardEntry::query()
            ->board(
                $entry->scope, $entry->period, (string) $entry->period_key, (int) $entry->scope_id,
                (int) $entry->exam_category_id, (int) $entry->subject_id, (int) $entry->grade_id,
            )
            ->count();

        // Being first of one is not winning anything.
        if ($outOf < max(1, (int) config('quiz.ranking.title_min_board'))) {
            return null;
        }

        return [
            'scope' => $entry->scope->value,
            'scope_id' => (int) $entry->scope_id,
            'place' => $this->placeName($student, $entry->scope),
            'period' => $entry->period->value,
            'period_key' => (string) $entry->period_key,
            'rank' => $entry->rank,
            'points' => $entry->points,
            'out_of' => $outOf,
            'as_of' => $entry->computed_at?->toIso8601String(),
        ];
    }

    /** @param  list<RankScope>|list<RankPeriod>  $order */
    private function position(array $order, string $value): int
    {
        foreach ($order as $i => $case) {
            if ($case->value === $value) {
                return $i;
            }
        }

        return count($order);
    }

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

    /**
     * The name of the board's place, as plain text - a school or district name is
     * a proper noun, not an interface label. Null for the overall board, and the
     * class board is named by its number ("Class 4") on the app's side.
     */
    private function placeName(Student $student, RankScope $scope): ?string
    {
        return match ($scope) {
            RankScope::Overall => null,
            RankScope::Grade => $student->grade?->number !== null ? 'Class '.$student->grade->number : null,
            RankScope::School => $student->school?->name_en,
            RankScope::SubDistrict => $student->subDistrict?->name_en,
            RankScope::District => $student->district?->name_en,
            RankScope::State => $student->state?->name_en,
        };
    }
}
