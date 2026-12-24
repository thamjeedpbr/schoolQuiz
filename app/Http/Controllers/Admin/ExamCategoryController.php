<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ResyncExamCategories;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Plan;
use App\Models\Question;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Exam category administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class ExamCategoryController extends AdminController
{
    use CrudController;

    private int $moved = 0;

    protected function model(): string
    {
        return ExamCategory::class;
    }

    protected function routeName(): string
    {
        return 'admin.exam-categories';
    }

    protected function viewPath(): string
    {
        return 'exam-categories';
    }

    protected function label(): string
    {
        return 'Exam category';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('exam_categories', 'code')->ignore($record)],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'short_name' => ['nullable', 'string', 'max:30'],
            'description' => ['nullable', 'array'],
            'description.ml' => ['nullable', 'string', 'max:500'],
            'description.en' => ['nullable', 'string', 'max:500'],
            'order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
            'in_timed_quiz' => ['boolean'],
            'is_published' => ['boolean'],
            'uses_grades' => ['boolean'],
            'grades' => ['nullable', 'array'],
            'grades.*' => ['integer', 'exists:grades,id'],
        ];
    }

    /**
     * Moves the students the changed mapping now decides differently for.
     *
     * @param  array<int, int|string>  $gradeIds
     */
    private function resync(array $gradeIds): int
    {
        $ids = array_values(array_map(intval(...), $gradeIds));

        return $ids === [] ? 0 : app(ResyncExamCategories::class)($ids);
    }

    /** Said out loud, because moving somebody between boards is not a small edit. */
    private function movedSuffix(int $moved): string
    {
        return $moved === 0 ? '' : " {$moved} student(s) moved to a different board.";
    }

    /**
     * The ticked classes ARE the rule: which classes belong to LSS, USS or NMMS is
     * this pivot and nothing else. Saving them is why this screen overrides save()
     * rather than using the trait's version unchanged.
     */
    public function save(Request $request, ?Model $record = null): ExamCategory
    {
        $validated = $this->withoutClassesIfNone($request->validate($this->rules($request, $record)));
        $attributes = $this->withOrder($this->attributes($validated, $request), $record);
        $grades = $validated['grades'] ?? [];
        $before = [];

        if ($record instanceof ExamCategory) {
            // Both sides matter: a class REMOVED from this category has to be
            // re-checked as well as one added to it.
            $before = $record->grades()->pluck('grades.id')->all();
            $record->update($attributes);
        } else {
            $record = ExamCategory::query()->create($attributes);
        }

        $record->grades()->sync($grades);

        // The map just changed; the students it decides for are moved now.
        $this->moved = $this->resync(array_unique([...$before, ...$grades]));

        return $record;
    }

    /** How many students the last save() moved to a different category. */
    public function movedStudents(): int
    {
        return $this->moved;
    }

    public function store(Request $request): RedirectResponse
    {
        $this->save($request);

        return $this->done(
            'admin.exam-categories.index',
            'Exam category created.'.$this->movedSuffix($this->moved),
        );
    }

    public function update(Request $request): RedirectResponse
    {
        $this->save($request, $this->record($request));

        return $this->done(
            'admin.exam-categories.index',
            'Exam category updated.'.$this->movedSuffix($this->moved),
        );
    }

    /**
     * A category without classes has none ticked. A ticked class would quietly
     * move every unlocked student of that class into it (ExamCategory::forGrade),
     * which is not what switching classes off means.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withoutClassesIfNone(array $validated): array
    {
        if (array_key_exists('uses_grades', $validated) && ! $validated['uses_grades']) {
            $validated['grades'] = [];
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        unset($validated['grades']);   // handled through the pivot

        return $validated;
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'grades' => Grade::query()->active()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
        ];
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['grades'];
    }

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var ExamCategory $record */
        return match (true) {
            $record->id === ExamCategory::defaultId() => 'This is the default category: everything without a category of its own belongs to it.',
            Question::query()->where('exam_category_id', $record->id)->exists() => 'This category has questions. They would all move to the default category. Untick Active instead.',
            Student::query()->where('exam_category_id', $record->id)->exists()
                || DB::table('student_category_progress')->where('exam_category_id', $record->id)->exists() => 'Students are in this category or have points saved in it. Untick Active instead.',
            Subscription::query()->where('exam_category_id', $record->id)->exists()
                || Plan::query()->where('exam_category_id', $record->id)->exists() => 'Plans or subscriptions belong to this category. Untick Active instead.',
            Subject::query()->where('exam_category_id', $record->id)->exists()
                || Level::query()->where('exam_category_id', $record->id)->exists() => 'This category still has subjects or levels. Delete them first, or untick Active instead.',
            default => null,
        };
    }
}
