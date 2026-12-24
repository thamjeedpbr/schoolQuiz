<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use App\Models\Topic;
use App\Support\AdminCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Topic administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class TopicController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Topic::class;
    }

    protected function routeName(): string
    {
        return 'admin.topics';
    }

    protected function viewPath(): string
    {
        return 'topics';
    }

    protected function inWorkingCategory(): bool
    {
        return true;
    }

    protected function label(): string
    {
        return 'Topic';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            // A topic hangs off a subject of the category it is filed under.
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->where(
                fn ($q) => $q->whereIn('id', Subject::query()->inExamCategory(AdminCategory::id())->select('id')),
            )],
            'grade_id' => ['nullable', 'integer', 'exists:grades,id'],
            'parent_id' => ['nullable', 'integer', Rule::exists('topics', 'id')->where(
                fn ($q) => $q->whereIn('id', Topic::query()->inExamCategory(AdminCategory::id())->select('id')),
            )],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:150'],
            'name.en' => ['nullable', 'string', 'max:150'],
            'order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'subjects' => Subject::query()->inExamCategory(AdminCategory::id())->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'grades' => Grade::query()->active()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
        ];
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['subject', 'grade'];
    }

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var Topic $record */
        return match (true) {
            Question::query()->where('topic_id', $record->id)->exists() => 'Questions are filed under this topic. Untick Active instead.',
            $record->children()->exists() => 'This topic has topics under it. Delete them first, or untick Active instead.',
            default => null,
        };
    }
}
