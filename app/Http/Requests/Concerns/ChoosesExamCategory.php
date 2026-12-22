<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\ExamCategory;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The exam category and class of a student, as sign-up, "add a child" and the
 * profile screen send them (docs/exam-tracks-plan.md, phase 6).
 *
 *  - A category is optional. Without one, the class decides it, exactly as before
 *    the choice existed - so an app build that only sends a class keeps working.
 *  - A category that uses classes (LSS, USS, NMMS) needs a class, and the class
 *    must be one ticked against that category: an LSS child in class 9 is a
 *    picker bug, not a student.
 *  - A category without classes (PSC, CAT) needs none. One that is sent anyway is
 *    kept - it is still the child's class at school - and ignored.
 */
trait ChoosesExamCategory
{
    /**
     * Rules for a new student.
     *
     * @return array<string, mixed>
     */
    protected function newStudentCategoryRules(): array
    {
        return [
            // Published: open for sign-up. A category can be built up with
            // content while active but before families can pick it.
            'exam_category_id' => ['nullable', 'integer', Rule::exists('exam_categories', 'id')
                ->where('is_active', true)->where('is_published', true)],
            'grade_id' => [
                Rule::requiredIf(fn (): bool => ExamCategory::usesGrades($this->chosenCategory())),
                'nullable', 'integer', Rule::exists('grades', 'id')->where('is_active', true),
            ],
        ];
    }

    /** The class must belong to the chosen category, when one is chosen and uses classes. */
    protected function checkClassInCategory(Validator $validator, ?Student $student = null): void
    {
        if ($validator->errors()->hasAny(['exam_category_id', 'grade_id'])) {
            return;
        }

        // Sent as null: back to automatic, where the class decides the category.
        if ($this->exists('exam_category_id') && $this->input('exam_category_id') === null) {
            return;
        }

        $explicit = $this->filled('exam_category_id');
        $categoryId = $explicit ? $this->integer('exam_category_id') : $student?->exam_category_id;

        // Only a category the family chose: an unchosen one follows the class.
        if (! ($explicit || ($student !== null && $student->exam_category_locked)) || ! ExamCategory::usesGrades($categoryId)) {
            return;
        }

        $gradeId = $this->filled('grade_id') ? $this->integer('grade_id') : $student?->grade_id;

        // Only what this request changes is checked: editing a name never fails
        // over a class that was fine when it was set.
        if (! $explicit && ! $this->filled('grade_id')) {
            return;
        }

        if ($gradeId === null) {
            $validator->errors()->add('grade_id', 'Choose a class for this exam.');

            return;
        }

        $ticked = DB::table('exam_category_grade')
            ->where('exam_category_id', $categoryId)
            ->where('grade_id', $gradeId)
            ->exists();

        if (! $ticked) {
            $validator->errors()->add('grade_id', 'This class is not part of that exam. Choose one of its classes.');
        }
    }

    private function chosenCategory(): ?int
    {
        return $this->filled('exam_category_id') ? $this->integer('exam_category_id') : null;
    }
}
