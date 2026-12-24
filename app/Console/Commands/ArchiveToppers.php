<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RankPeriod;
use App\Models\LeaderboardEntry;
use App\Models\TopperAward;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Freezes the winners of a closed period.
 *
 * Leaderboard rows are rebuilt constantly; these are written once and never
 * touched, so "March's district topper in Maths" stays correct however often the
 * boards are recomputed afterwards.
 *
 * The closed period's boards are rebuilt first. The scheduled refresh only ever
 * builds the period in progress, so its last pass over a week ran before the
 * week's last answers did. Tied students all keep their shared place, and a
 * student with no points has won nothing.
 *
 * Running it again for the same period corrects that period's record.
 */
final class ArchiveToppers extends Command
{
    protected $signature = 'quiz:archive-toppers
                            {--period=monthly : which period closed}
                            {--date= : a date inside the closed period, defaults to yesterday}
                            {--top= : how many places to keep}';

    protected $description = 'Record the winners of a closed leaderboard period';

    private const BOARD = ['scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id', 'period', 'period_key'];

    public function handle(LeaderboardRefresher $refresher): int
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

        $refresher->buildPeriod($period, true, $refresher->activeSubjects(), $refresher->activeCategoryIds(), $at);

        $winners = LeaderboardEntry::query()
            ->where('period', $period)
            ->where('period_key', $periodKey)
            ->where('rank', '<=', $top)
            ->where('points', '>', 0)
            ->get();

        DB::transaction(function () use ($winners): void {
            foreach ($winners->groupBy(fn (LeaderboardEntry $e): string => implode('|', $e->only(['exam_category_id', 'subject_id', 'grade_id', 'scope_id'])).'|'.$e->scope->value) as $places) {
                /** @var LeaderboardEntry $first */
                $first = $places->first();

                // Anyone an earlier run recorded on this board who did not win it.
                TopperAward::query()
                    ->where($first->only(self::BOARD))
                    ->whereNotIn('student_id', $places->pluck('student_id'))
                    ->delete();

                foreach ($places as $entry) {
                    TopperAward::query()->updateOrCreate(
                        [...$entry->only(self::BOARD), 'student_id' => $entry->student_id],
                        ['rank' => $entry->rank, 'points' => $entry->points, 'awarded_at' => now()],
                    );
                }
            }
        });

        $this->info("Archived {$winners->count()} topper placings for {$period->value} {$periodKey}.");

        return self::SUCCESS;
    }
}
