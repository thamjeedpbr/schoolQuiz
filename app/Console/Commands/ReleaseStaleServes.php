<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\QuestionStateStatus;
use App\Models\UserQuestionState;
use Illuminate\Console\Command;

/**
 * Returns abandoned questions to the pool.
 *
 * A question handed out is reserved so two requests cannot be given the same one.
 * If the student closes the app without answering, that reservation would keep the
 * question out of their feed forever - this releases anything held longer than the
 * grace window.
 */
final class ReleaseStaleServes extends Command
{
    protected $signature = 'quiz:release-stale-serves';

    protected $description = 'Return served-but-unanswered questions to the feed pool';

    public function handle(): int
    {
        $cutoff = now()->subMinutes((int) config('quiz.feed.serve_grace_minutes'));

        $stale = UserQuestionState::query()
            ->where('status', QuestionStateStatus::Served)
            ->whereNotNull('served_at')
            ->where('served_at', '<', $cutoff);

        // A question served for the first time and abandoned has no history worth
        // keeping, so the row goes.
        $discarded = (clone $stale)->where('attempts', 0)->delete();

        // One the student had already got wrong does: dropping the row would reset
        // their attempt count and lose the review schedule, effectively forgiving
        // the mistake. Put it back where it was instead.
        $restored = (clone $stale)->where('attempts', '>', 0)->update([
            'status' => QuestionStateStatus::Wrong,
            'served_at' => null,
        ]);

        $this->info("Released {$discarded} unseen and restored {$restored} previously wrong questions.");

        return self::SUCCESS;
    }
}
