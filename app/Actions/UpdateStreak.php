<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\StudentProfile;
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
    public function __invoke(StudentProfile $profile): void
    {
        $today = CarbonImmutable::parse(PeriodKey::day())->startOfDay();
        $last = $profile->last_activity_date?->startOfDay();

        if ($last !== null && $last->equalTo($today)) {
            return;   // already counted today
        }

        $profile->streak_current = $last !== null && $last->addDay()->equalTo($today)
            ? $profile->streak_current + 1
            : 1;

        $profile->streak_best = max($profile->streak_best, $profile->streak_current);
        $profile->last_activity_date = $today;

        $profile->save();
    }
}
