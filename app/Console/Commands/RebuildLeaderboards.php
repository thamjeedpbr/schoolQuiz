<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RankPeriod;
use App\Services\Ranking\LeaderboardRefresher;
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
 *
 * The scheduler does not call this - it runs quiz:refresh-leaderboards, on the
 * intervals set in the panel. This is the by-hand rebuild.
 */
final class RebuildLeaderboards extends Command
{
    protected $signature = 'quiz:rebuild-leaderboards
                            {--period=* : daily, weekly, monthly, yearly, all_time. Defaults to all.}
                            {--subjects : also build the per-subject boards}
                            {--categories : no longer needed - every category\'s boards are always built}';

    protected $description = 'Rebuild leaderboard entries from the daily rollup';

    public function handle(LeaderboardRefresher $refresher): int
    {
        $periods = $this->periods();

        if ($periods === []) {
            $this->error('No valid period given.');

            return self::FAILURE;
        }

        $subjects = $this->option('subjects') ? $refresher->activeSubjects() : [];

        // Students are ranked inside their own exam category, and the admin
        // reports show the working category's boards, so each category's main
        // boards are built every time. The board of everybody (category 0) is
        // read by nothing any more, and is built only while no category exists
        // (LeaderboardRefresher::buildPeriod).
        $categoryIds = $refresher->activeCategoryIds();

        $boards = 0;
        $rows = 0;

        foreach ($periods as $period) {
            [$b, $r] = $refresher->buildPeriod($period, true, $subjects, $categoryIds);
            $boards += $b;
            $rows += $r;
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
}
