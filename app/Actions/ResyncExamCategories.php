<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Student;

/**
 * Puts unlocked students back on the category their class says they belong to.
 *
 * This exists because the rule moved. `StudentObserver` used to recompute the
 * category on EVERY save of a student, which kept the mapping true at the cost
 * of a join with an `exists` on the hottest write in the app - twice per answered
 * question, to recalculate something that had not changed.
 *
 * The observer now recomputes only when the answer can actually differ: a new
 * student, a changed class, a lock being released, or a category never set. That
 * leaves exactly one case uncovered - an administrator re-ticking which classes
 * belong to a category - and this is that case, run at the point the mapping
 * changes rather than paid for on every write forever.
 *
 * Locked students are never touched. `exam_category_locked` means somebody chose
 * that board deliberately, and a mapping change must not overrule them.
 */
final class ResyncExamCategories
{
    public function __construct(private readonly StartTrial $startTrial) {}

    /**
     * @param  list<int>|null  $gradeIds  the classes to re-check; null means all of them
     * @return int how many students moved
     */
    public function __invoke(?array $gradeIds = null): int
    {
        $grades = Grade::query()
            ->when($gradeIds !== null, fn ($q) => $q->whereIn('id', $gradeIds ?? []))
            ->pluck('id');

        $moved = 0;

        foreach ($grades as $gradeId) {
            $categoryId = ExamCategory::forGrade((int) $gradeId)?->id;

            $query = Student::query()
                ->where('exam_category_locked', false)
                ->where('grade_id', $gradeId);

            // Only the rows that are actually wrong, so a no-op change is a
            // read rather than a write across every student in a class.
            if ($categoryId === null) {
                $query->whereNotNull('exam_category_id');
            } else {
                $query->where(fn ($q) => $q
                    ->whereNull('exam_category_id')
                    ->orWhere('exam_category_id', '!=', $categoryId));
            }

            $ids = $query->pluck('id');

            if ($ids->isEmpty()) {
                continue;
            }

            // A mass update, which does NOT fire the observer - that is the point:
            // the value being written is the one the observer would have derived.
            $moved += Student::query()->whereKey($ids)->update(['exam_category_id' => $categoryId]);

            // What the observer would also have done: a student moved into a
            // category they have no plan for gets that category's trial.
            Student::query()->whereKey($ids)->whereHas('subscriptions')
                ->each(fn (Student $student) => $this->startTrial->forStudent($student));
        }

        return $moved;
    }
}
