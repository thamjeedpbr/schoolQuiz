<?php

declare(strict_types=1);

namespace App\Services\Ranking;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds leaderboard_entries from daily_student_stats.
 *
 * One method covers every board. The scope column becomes the PARTITION BY, so a
 * single query ranks every school, or every district, in one pass rather than one
 * query per school. Subject, exam category and class are filters that combine with
 * any scope.
 *
 * Ties break points -> accuracy -> who got there first, so two students on equal
 * points are not ordered arbitrarily.
 */
final class LeaderboardBuilder
{
    /**
     * Build one board and return how many rows it wrote.
     *
     * @param  int  $subjectId  0 for all subjects
     * @param  int  $examCategoryId  0 for all exam categories
     * @param  int  $gradeId  0 for all classes
     */
    public function build(
        RankScope $scope,
        RankPeriod $period,
        ?CarbonImmutable $at = null,
        int $subjectId = 0,
        int $examCategoryId = 0,
        int $gradeId = 0,
    ): int {
        $periodKey = PeriodKey::for($period, $at);
        [$from, $to] = PeriodKey::range($period, $at);

        $scopeColumn = $scope->column();
        $scopeSelect = $scopeColumn ?? '0';

        // Rebuild rather than merge: a student who stopped answering must drop off
        // the board, which an upsert-only pass would never do.
        DB::table('leaderboard_entries')
            ->where('scope', $scope->value)
            ->where('exam_category_id', $examCategoryId)
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->where('period', $period->value)
            ->where('period_key', $periodKey)
            ->delete();

        // Positional bindings throughout: PDO refuses to reuse a named placeholder
        // when prepare emulation is off, and subject_id is needed twice.
        $selectBindings = [
            $scope->value, $examCategoryId, $subjectId, $gradeId,
            $period->value, $periodKey,
        ];

        $filterBindings = [$from->toDateString(), $to->toDateString(), $subjectId];
        $filters = 'stat_date BETWEEN ? AND ? AND subject_id = ?';

        // An exam board ranks the children who sit that exam NOW, on everything
        // they have answered - the same points the all-exams board gives them.
        // Filtering the rollup's own exam_category_id instead would count only the
        // days spent in the category, so a child who changed class (or answered
        // before their category was set) would show fewer points here than on the
        // main board.
        if ($examCategoryId !== 0) {
            $filters .= ' AND student_id IN (SELECT id FROM students WHERE exam_category_id = ?)';
            $filterBindings[] = $examCategoryId;
        }

        if ($gradeId !== 0) {
            $filters .= ' AND student_grade_id = ?';
            $filterBindings[] = $gradeId;
        }

        // A scoped board only means anything for students who belong to something -
        // a student with no school is not "rank 1 of school 0".
        if ($scopeColumn !== null) {
            $filters .= " AND {$scopeColumn} <> 0";
        }

        $groupBy = $scopeColumn === null ? 'student_id' : "{$scopeColumn}, student_id";
        // Partition on the derived alias, not the source column - the subquery has
        // already renamed it to scope_id.
        $partitionBy = $scopeColumn === null ? '' : 'PARTITION BY scope_id ';

        // `rank` is a reserved word in MySQL 8 and has to be quoted.
        DB::insert(<<<SQL
            INSERT INTO leaderboard_entries
                (`scope`, `scope_id`, `exam_category_id`, `subject_id`, `grade_id`,
                 `period`, `period_key`, `student_id`, `points`, `answered`, `correct`,
                 `accuracy`, `rank`, `computed_at`)
            SELECT
                ?, scope_id, ?, ?, ?,
                ?, ?, student_id, points, answered, correct, accuracy,
                RANK() OVER ({$partitionBy}ORDER BY points DESC, accuracy DESC, first_at ASC),
                NOW()
            FROM (
                SELECT
                    {$scopeSelect} AS scope_id,
                    student_id,
                    SUM(points) AS points,
                    SUM(answered) AS answered,
                    SUM(correct) AS correct,
                    ROUND(SUM(correct) / NULLIF(SUM(answered), 0) * 100, 2) AS accuracy,
                    MIN(stat_date) AS first_at
                FROM daily_student_stats
                WHERE {$filters}
                GROUP BY {$groupBy}
                HAVING SUM(answered) > 0
            ) AS totals
            SQL, [...$selectBindings, ...$filterBindings]);

        return DB::table('leaderboard_entries')
            ->where('scope', $scope->value)
            ->where('exam_category_id', $examCategoryId)
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->where('period', $period->value)
            ->where('period_key', $periodKey)
            ->count();
    }
}
