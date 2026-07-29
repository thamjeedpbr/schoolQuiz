<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Student;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;

/**
 * The daily practice streak.
 *
 * Answering anything today counts. Answering again the same day changes nothing,
 * a gap of exactly one day extends the run, and a longer gap starts it over.
 *
 * "Today" comes from PeriodKey, the same definition daily rewards and daily
 * leaderboards use, so a student cannot see a streak that disagrees with the board.
 */
final class UpdateStreak
{
    public function __invoke(Student $student): void
    {
        $today = CarbonImmutable::parse(PeriodKey::day())->startOfDay();
        $last = $student->last_activity_date?->startOfDay();

        if ($last !== null && $last->equalTo($today)) {
            return;   // already counted today
        }

        $student->streak_current = $last !== null && $last->addDay()->equalTo($today)
            ? $student->streak_current + 1
            : 1;

        $student->streak_best = max($student->streak_best, $student->streak_current);
        $student->last_activity_date = $today;

        $student->save();
    }
}
