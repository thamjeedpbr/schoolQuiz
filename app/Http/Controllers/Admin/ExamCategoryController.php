<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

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
            'is_published' => ['boolean'],
            'grades' => ['nullable', 'array'],
            'grades.*' => ['integer', 'exists:grades,id'],
        ];
    }

    /**
     * The ticked classes ARE the rule: which classes belong to LSS, USS or NMMS is
     * this pivot and nothing else. Saving them is why this screen overrides store
     * and update rather than using the trait's versions unchanged.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->rules($request));

        $category = ExamCategory::query()->create($this->attributes($validated, $request));
        $category->grades()->sync($validated['grades'] ?? []);

        return $this->done('admin.exam-categories.index', 'Exam category created.');
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var ExamCategory $record */
        $record = $this->record($request);

        $validated = $request->validate($this->rules($request, $record));

        $record->update($this->attributes($validated, $request));
        $record->grades()->sync($validated['grades'] ?? []);

        return $this->done('admin.exam-categories.index', 'Exam category updated.');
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
