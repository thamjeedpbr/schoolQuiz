<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Level;
use App\Models\Student;

/**
 * Recomputes a student's level from their points.
 *
 * The level is derived, never incremented: it is the highest level whose
 * points_required they have reached. That means the curve can be re-costed or extended
 * at any time and everybody's level simply recalculates - no migration, no drift.
 *
 * Returns true when the student just went up, so the answer response can tell the
 * app to celebrate.
 */
final class RecalculateLevel
{
    public function __invoke(Student $student): bool
    {
        // Null when no curve has been seeded yet - everybody stays at level 1.
        $reached = Level::forPoints($student->points_total, $student->exam_category_id);
        $level = $reached === null ? 1 : $reached->level_number;

        if ($level <= $student->level) {
            return false;
        }

        $student->forceFill(['level' => $level])->save();

        return true;
    }
}
