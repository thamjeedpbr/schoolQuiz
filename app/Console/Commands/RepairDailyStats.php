<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RollupDailyStats;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Recomputes the daily rollup straight from question_responses.
 *
 * The rollup is written incrementally as students answer, so this is a
 * reconciliation rather than the main path. If the two ever disagree, the
 * responses are the truth and this makes the rollup match them.
 */
final class RepairDailyStats extends Command
{
    protected $signature = 'quiz:repair-daily-stats
                            {--days=2 : how many days back to recompute}
                            {--from= : explicit start date, YYYY-MM-DD}
                            {--to= : explicit end date, YYYY-MM-DD}';

    protected $description = 'Recompute the daily rollup from the answer records';

    public function handle(RollupDailyStats $rollup): int
    {
        $to = $this->option('to') ?? PeriodKey::day();
        $from = $this->option('from')
            ?? CarbonImmutable::parse($to)->subDays(max(0, (int) $this->option('days')))->toDateString();

        $written = $rollup->rebuild($from, $to);

        $this->info("Rebuilt {$written} rollup rows for {$from} to {$to}.");

        return self::SUCCESS;
    }
}
