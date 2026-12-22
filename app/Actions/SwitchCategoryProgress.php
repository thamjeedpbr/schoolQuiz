<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ExamCategory;
use App\Models\Student;
use App\Models\StudentCategoryProgress;
use App\Services\Levels\LevelLadder;

/**
 * Moves a student's points, XP, level and streak with them when their exam category
 * changes: LSS points stay in LSS, PSC points in PSC (docs/exam-tracks-plan.md,
 * decision 1).
 *
 * The counters on `students` are the progress of the category the student is on.
 * Leaving it parks them in `student_category_progress`; arriving loads that
 * category's parked row - or a fresh start - onto the student, and removes the
 * row, so the current category never has two copies that could disagree.
 *
 * Run from StudentObserver::updating, so every way a category changes takes it:
 * a family's choice, a new class, a released lock, and ResyncExamCategories.
 * It only sets attributes on the student being saved; that save writes them.
 */
final class SwitchCategoryProgress
{
    public function __invoke(Student $student): void
    {
        $default = ExamCategory::defaultId();
        $from = self::id($student->getOriginal('exam_category_id')) ?? $default;
        $to = self::id($student->exam_category_id) ?? $default;

        if ($from === $to) {
            return;
        }

        // The stored counters, not the model's: the model may have been loaded
        // before an answer this request recorded with an atomic increment.
        $current = Student::query()->whereKey($student->id)->first(StudentCategoryProgress::COUNTERS);

        if ($from !== null && $current !== null) {
            StudentCategoryProgress::query()->updateOrCreate(
                ['student_id' => $student->id, 'exam_category_id' => $from],
                $current->only(StudentCategoryProgress::COUNTERS),
            );
        }

        $parked = $to === null ? null : StudentCategoryProgress::query()
            ->where('student_id', $student->id)
            ->where('exam_category_id', $to)
            ->first();

        $progress = $parked?->only(StudentCategoryProgress::COUNTERS) ?? StudentCategoryProgress::FRESH;

        // The ladder may have been re-costed while the student was away. A
        // cheaper one can lift them; a dearer one never takes a level back.
        $progress['level'] = max(
            (int) $progress['level'],
            LevelLadder::for($to)->levelFor((int) $progress['xp_total']),
        );

        $student->forceFill($progress);
        $parked?->delete();
    }

    private static function id(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
