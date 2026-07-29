<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\ExamCategory;
use App\Models\Student;

/**
 * Keeps the two derived groupings on a student in sync:
 *
 *  - geography, copied from the chosen school, so school / sub-district / district
 *    / state rankings are single-table group-bys with no joins;
 *  - exam category, derived from the class via exam_category_grade, so a student
 *    who moves from class 4 to class 5 moves from the LSS board to the USS board
 *    automatically.
 *
 * The rule is deliberately unconditional rather than clever: while
 * exam_category_locked is false the category always matches the class. A caller
 * that wants a student on a different board sets exam_category_id AND
 * exam_category_locked together - the lock is never inferred from a write.
 */
final class StudentObserver
{
    public function saving(Student $student): void
    {
        if ($student->isDirty('school_id')) {
            $this->syncGeography($student);
        }

        if (! $student->exam_category_locked) {
            $student->exam_category_id = ExamCategory::forGrade($student->grade_id)?->id;
        }
    }

    private function syncGeography(Student $student): void
    {
        $school = $student->school_id === null ? null : $student->school()->getResults();

        $student->sub_district_id = $school?->sub_district_id;
        $student->district_id = $school?->district_id;
        $student->state_id = $school?->state_id;
    }
}
