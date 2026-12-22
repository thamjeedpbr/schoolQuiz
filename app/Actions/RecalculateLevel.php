<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Student;
use App\Services\Levels\LevelLadder;

/**
 * Recomputes a student's level from their XP.
 *
 * The level is the highest one their XP has reached, so the ladder can be
 * re-costed or extended at any time. It only ever goes up: a level that got
 * dearer is still held by the children who had already reached it.
 *
 * Returns true when the student just went up, so the answer response can tell the
 * app to celebrate.
 */
final class RecalculateLevel
{
    public function __invoke(Student $student): bool
    {
        $level = LevelLadder::for($student->exam_category_id)->levelFor($student->xp_total);

        if ($level <= $student->level) {
            return false;
        }

        $student->forceFill(['level' => $level])->save();

        return true;
    }
}
