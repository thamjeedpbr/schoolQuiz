<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Student;
use App\Models\SubDistrict;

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
        if ($student->isDirty(['school_id', 'district_id', 'sub_district_id'])) {
            $this->syncGeography($student);
        }

        if (! $student->exam_category_locked) {
            $student->exam_category_id = ExamCategory::forGrade($student->grade_id)?->id;
        }
    }

    /**
     * A school decides where a student is. Without one, an explicitly chosen
     * district or sub-district stands in.
     *
     * That second half exists because a child whose school is not in the master
     * list used to have NO geography at all - the columns were nulled - which
     * quietly dropped them from the district and sub-district boards for good.
     * They typed a school name, so they clearly have one; the app just does not
     * know its id. Where they picked a district while searching, we keep it.
     *
     * The school still wins whenever there is one: a school's own district is a
     * fact, and a hand-picked one is at best a guess that can disagree with it.
     */
    private function syncGeography(Student $student): void
    {
        $school = $student->school_id === null ? null : $student->school()->getResults();

        if ($school !== null) {
            $student->sub_district_id = $school->sub_district_id;
            $student->district_id = $school->district_id;
            $student->state_id = $school->state_id;

            return;
        }

        // A sub-district implies its district, and a district its state, so the
        // caller never has to send all three - and cannot send three that
        // contradict each other.
        if ($student->sub_district_id !== null) {
            $sub = SubDistrict::query()->find($student->sub_district_id);

            $student->district_id = $sub?->district_id;
            $student->state_id = $sub?->district?->state_id;

            return;
        }

        if ($student->district_id !== null) {
            $student->state_id = District::query()->find($student->district_id)?->state_id;

            return;
        }

        $student->state_id = null;
    }
}
