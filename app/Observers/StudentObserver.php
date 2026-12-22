<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\SwitchCategoryProgress;
use App\Actions\StartTrial;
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
    /**
     * Plans are sold per exam category, so a student moved into a category they
     * have never been in starts that category's free trial.
     *
     * Only for a student already in the subscription system (one with any row):
     * a student is put on their first trial by RegisterStudent, explicitly, not
     * by whichever code path happens to save one.
     */
    public function updated(Student $student): void
    {
        if ($student->wasChanged('exam_category_id') && $student->subscriptions()->exists()) {
            app(StartTrial::class)->forStudent($student);
        }
    }

    public function saving(Student $student): void
    {
        if ($student->isDirty(['school_id', 'district_id', 'sub_district_id'])) {
            $this->syncGeography($student);
        }

        /*
         * Only when the answer can have changed.
         *
         * This used to run on every save, unconditionally - and the lookup under
         * it is a join with an `exists`. On the answer path a student is saved
         * more than once per question, so the most-run write in the app carried
         * two of those to recalculate a value that cannot move unless the class,
         * the lock, or the class-to-category map does.
         *
         * The map is the one input this cannot see from here. When an
         * administrator re-ticks which classes belong to a category, the
         * ExamCategory screen runs `ResyncExamCategories` for the classes it
         * touched - the same rule, applied where the change happens rather than
         * paid for on every write forever.
         */
        $mayHaveChanged = ! $student->exists
            || $student->isDirty('grade_id')
            || $student->isDirty('exam_category_locked')
            // Somebody has written the column on an unlocked student. Recomputing
            // is what makes that write not stick, which is the whole rule: while
            // the lock is off, the class decides and nothing else does.
            || $student->isDirty('exam_category_id')
            || $student->exam_category_id === null;

        if (! $student->exam_category_locked && $mayHaveChanged) {
            $student->exam_category_id = ExamCategory::forGrade($student->grade_id)?->id;
        }
    }

    /**
     * Points, level and streak belong to a category: a change of category, from
     * whatever cause, parks the old category's and loads the new one's. After
     * saving(), so a category derived from a new class is the one it sees.
     */
    public function updating(Student $student): void
    {
        if ($student->isDirty('exam_category_id')) {
            app(SwitchCategoryProgress::class)($student);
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
