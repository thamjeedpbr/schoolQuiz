<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RankPeriod;
use App\Models\LeaderboardEntry;
use App\Models\TopperAward;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Freezes the winners of a closed period.
 *
 * Leaderboard rows are rebuilt constantly; these are written once and never
 * touched, so "March's district topper in Maths" stays correct however often the
 * boards are recomputed afterwards.
 */
final class ArchiveToppers extends Command
{
    protected $signature = 'quiz:archive-toppers
                            {--period=monthly : which period closed}
                            {--date= : a date inside the closed period, defaults to yesterday}
                            {--top= : how many places to keep}';

    protected $description = 'Record the winners of a closed leaderboard period';

    public function handle(): int
    {
        $period = RankPeriod::tryFrom((string) $this->option('period'));

        if ($period === null || $period === RankPeriod::AllTime) {
            $this->error('Give a closing period: daily, weekly, monthly or yearly.');

            return self::FAILURE;
        }

        // Yesterday by default, so a job running just after midnight archives the
        // period that has actually finished rather than the one in progress.
        $at = CarbonImmutable::parse($this->option('date') ?? 'yesterday');
        $periodKey = PeriodKey::for($period, $at);
        $top = (int) ($this->option('top') ?? config('quiz.ranking.topper_count'));

        $winners = LeaderboardEntry::query()
            ->where('period', $period)
            ->where('period_key', $periodKey)
            ->where('rank', '<=', $top)
            ->get();

        $archived = 0;

        foreach ($winners as $entry) {
            TopperAward::query()->updateOrCreate(
                [
                    'scope' => $entry->scope,
                    'scope_id' => $entry->scope_id,
                    'exam_category_id' => $entry->exam_category_id,
                    'subject_id' => $entry->subject_id,
                    'grade_id' => $entry->grade_id,
                    'period' => $entry->period,
                    'period_key' => $entry->period_key,
                    'rank' => $entry->rank,
                ],
                [
                    'student_id' => $entry->student_id,
                    'points' => $entry->points,
                    'awarded_at' => now(),
                ],
            );

            $archived++;
        }

        $this->info("Archived {$archived} topper placings for {$period->value} {$periodKey}.");

        return self::SUCCESS;
    }
}
