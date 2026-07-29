<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Level;
use App\Models\StudentProfile;

/**
 * Recomputes a student's level from their XP.
 *
 * The level is derived, never incremented: it is the highest level whose
 * xp_required they have reached. That means the curve can be re-costed or extended
 * at any time and everybody's level simply recalculates - no migration, no drift.
 *
 * Returns true when the student just went up, so the answer response can tell the
 * app to celebrate.
 */
final class RecalculateLevel
{
    public function __invoke(StudentProfile $profile): bool
    {
        // Null when no curve has been seeded yet - everybody stays at level 1.
        $reached = Level::forXp($profile->xp_total);
        $level = $reached === null ? 1 : $reached->level_number;

        if ($level <= $profile->level) {
            return false;
        }

        $profile->forceFill(['level' => $level])->save();

        return true;
    }
}
