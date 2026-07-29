<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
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
                            {--categories : also build the per-exam-category boards}';

    protected $description = 'Rebuild leaderboard entries from the daily rollup';

    public function handle(LeaderboardBuilder $builder): int
    {
        $periods = $this->periods();

        if ($periods === []) {
            $this->error('No valid period given.');

            return self::FAILURE;
        }

        $subjectIds = $this->option('subjects') ? $this->activeSubjectIds() : [];
        $categoryIds = $this->option('categories') ? $this->activeCategoryIds() : [];

        $boards = 0;
        $rows = 0;

        foreach ($periods as $period) {
            foreach (RankScope::cases() as $scope) {
                // The main board: everyone, all subjects, all categories.
                $rows += $builder->build($scope, $period);
                $boards++;

                foreach ($subjectIds as $subjectId) {
                    $rows += $builder->build($scope, $period, subjectId: $subjectId);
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

        if ($subjectIds === [] || $categoryIds === []) {
            $this->comment('Skipped: '
                .($subjectIds === [] ? 'per-subject boards ' : '')
                .($categoryIds === [] ? 'per-category boards' : '')
                .' - pass --subjects / --categories to include them.');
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
     * Only subjects anyone has actually answered - building empty boards for the
     * rest is pure waste.
     *
     * @return list<int>
     */
    private function activeSubjectIds(): array
    {
        return DailyUserStat::query()
            ->where('subject_id', '!=', 0)
            ->distinct()
            ->pluck('subject_id')
            ->map(fn (int $id): int => $id)
            ->all();
    }

    /** @return list<int> */
    private function activeCategoryIds(): array
    {
        return ExamCategory::query()->active()->pluck('id')->map(fn (int $id): int => $id)->all();
    }
}
