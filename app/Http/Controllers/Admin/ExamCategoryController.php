<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ResyncExamCategories;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\ExamCategory;
use App\Models\Grade;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Exam category administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class ExamCategoryController extends AdminController
{
    use CrudController;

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
     * this pivot and nothing else. Saving them is why this screen overrides store
     * and update rather than using the trait's versions unchanged.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $this->withoutClassesIfNone($request->validate($this->rules($request)));

        $category = ExamCategory::query()->create($this->attributes($validated, $request));
        $category->grades()->sync($validated['grades'] ?? []);

        // The map just changed; the students it decides for are moved now.
        $moved = $this->resync($validated['grades'] ?? []);

        return $this->done(
            'admin.exam-categories.index',
            'Exam category created.'.$this->movedSuffix($moved),
        );
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var ExamCategory $record */
        $record = $this->record($request);

        $validated = $this->withoutClassesIfNone($request->validate($this->rules($request, $record)));

        // Both sides matter: a class REMOVED from this category has to be
        // re-checked as well as one added to it.
        $before = $record->grades()->pluck('grades.id')->all();

        $record->update($this->attributes($validated, $request));
        $record->grades()->sync($validated['grades'] ?? []);

        $moved = $this->resync(array_unique([...$before, ...($validated['grades'] ?? [])]));

        return $this->done(
            'admin.exam-categories.index',
            'Exam category updated.'.$this->movedSuffix($moved),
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
}
