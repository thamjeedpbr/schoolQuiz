<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
use App\Models\Subject;
use App\Services\Ranking\LeaderboardBuilder;
use Illuminate\Console\Command;

/**
 * Rebuilds the boards.
 *
 * The set built is deliberately bounded and reported, rather than every
 * combination of scope, subject, class and exam category - that product runs to
 * thousands of boards, most of which nobody asks for. What is built:
 *
 *   every scope x the chosen periods, all subjects, all categories   (the main boards)
 *   every scope x the chosen periods, per subject                    (subject boards)
 *   every scope x the chosen periods, per exam category              (LSS/USS/NMMS boards)
 *
 * Anything outside that set has no rows, which is why the count is logged: a
 * silently missing board looks identical to an empty one.
 */
final class RebuildLeaderboards extends Command
{
    protected $signature = 'quiz:rebuild-leaderboards
                            {--period=* : daily, weekly, monthly, yearly, all_time. Defaults to all.}
                            {--subjects : also build the per-subject boards}
                            {--categories : no longer needed - every category\'s boards are always built}';

    protected $description = 'Rebuild leaderboard entries from the daily rollup';

    public function handle(LeaderboardBuilder $builder): int
    {
        $periods = $this->periods();

        if ($periods === []) {
            $this->error('No valid period given.');

            return self::FAILURE;
        }

        // subject id => the category its board is kept under.
        $subjects = $this->option('subjects') ? $this->activeSubjects() : [];

        // Students are ranked inside their own exam category, so every
        // category's main boards are built every time - they are the boards the
        // app shows. The board of everybody (category 0) stays, for the admin
        // panel's reports.
        $categoryIds = $this->activeCategoryIds();

        $boards = 0;
        $rows = 0;

        foreach ($periods as $period) {
            foreach (RankScope::cases() as $scope) {
                // The main board: everyone, all subjects, all categories.
                $rows += $builder->build($scope, $period);
                $boards++;

                foreach ($subjects as $subjectId => $categoryId) {
                    $rows += $builder->build($scope, $period, subjectId: $subjectId, examCategoryId: $categoryId);
                    $boards++;
                }

                foreach ($categoryIds as $categoryId) {
                    $rows += $builder->build($scope, $period, examCategoryId: $categoryId);
                    $boards++;
                }
            }
        }

        $this->info(sprintf(
            'Built %d boards (%d rows) for: %s.',
            $boards,
            $rows,
            implode(', ', array_map(fn (RankPeriod $p): string => $p->value, $periods)),
        ));

        if ($subjects === []) {
            $this->comment('Skipped: per-subject boards - pass --subjects to include them.');
        }

        return self::SUCCESS;
    }

    /** @return list<RankPeriod> */
    private function periods(): array
    {
        $given = (array) $this->option('period');

        if ($given === []) {
            return RankPeriod::cases();
        }

        return array_values(array_filter(array_map(
            static fn (string $value): ?RankPeriod => RankPeriod::tryFrom($value),
            $given,
        )));
    }

    /**
     * Subjects anybody has answered, each with the category its board belongs
     * to - a subject is one category's, so its board is that category's too.
     *
     * @return array<int, int> subject id => board category id
     */
    private function activeSubjects(): array
    {
        $ids = DailyUserStat::query()
            ->where('subject_id', '!=', 0)
            ->distinct()
            ->pluck('subject_id');

        return Subject::query()
            ->whereIn('id', $ids)
            ->pluck('exam_category_id', 'id')
            ->map(fn (?int $categoryId): int => ExamCategory::boardId($categoryId))
            ->all();
    }

    /** @return list<int> */
    private function activeCategoryIds(): array
    {
        return ExamCategory::query()->active()->pluck('id')->map(fn (int $id): int => $id)->all();
    }
}
