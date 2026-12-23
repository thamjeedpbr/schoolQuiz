<?php

declare(strict_types=1);

namespace App\Services\DailyQuiz;

use App\Enums\Medium;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Support\DailyQuizRules;
use Illuminate\Database\Eloquent\Builder;

/** The figures on the panel's Daily quiz screen. */
final class DailyQuizReport
{
    public function __construct(private readonly DailyQuizPool $pool) {}

    /**
     * For each class (one row for a category without classes) and medium: how
     * many questions qualify, how many of them are the class's own, and how many
     * a set built now would hold.
     *
     * @return list<array{class: string, medium: string, own: int, total: int, served: int}>
     */
    public function counts(ExamCategory $category, DailyQuizRules $rules): array
    {
        $grades = $category->uses_grades ? $category->grades()->orderBy('number')->get() : collect([null]);
        $rows = [];

        foreach ($grades as $grade) {
            foreach (Medium::cases() as $medium) {
                $steps = $this->pool->classSteps($grade?->id, $rules);

                $found = array_map(
                    fn (callable $step): int => $step($this->pool->query($category->id, $medium, $rules))->count(),
                    $steps,
                );
                $total = array_sum($found);

                $rows[] = [
                    'class' => $grade === null ? 'Everyone' : 'Class '.$grade->number,
                    'medium' => $medium->label(),
                    'own' => $found[0],
                    'total' => $total,
                    'served' => min($rules->size, $total),
                ];
            }
        }

        return $rows;
    }

    /**
     * Why questions of this category are not in the pool. A question can be
     * counted under more than one reason.
     *
     * @return array<string, int>
     */
    public function leftOut(ExamCategory $category, DailyQuizRules $rules): array
    {
        $all = fn (): Builder => Question::query()->inExamCategory($category->id);
        $live = fn (): Builder => $all()->servable();
        $photos = fn (): Builder => $live()->where(fn (Builder $q) => $q
            ->where('questions.type', 'image_identify')
            ->orWhereHas('media', fn (Builder $q) => $q->where('collection_name', Question::IMAGE)));

        return array_filter([
            'Not published or not verified' => $all()->count() - $live()->count(),
            'Subject not ticked' => $live()->whereIn('subject_id', $rules->excludedSubjectIds)->count(),
            'Difficulty not ticked' => $live()->whereNotIn('difficulty', $rules->difficulties)->count(),
            'Question type not ticked' => $live()->whereNotIn('type', [...$rules->types, 'image_identify'])->count(),
            'Premium' => $rules->premium ? 0 : $live()->where('is_premium', true)->count(),
            'Pinned to a level' => $rules->levelPinned ? 0 : $live()->whereNotNull('level_id')->count(),
            'Group only' => $rules->groupOnly ? 0 : $live()->where('is_general', false)->count(),
            'Photo questions' => $rules->photo ? 0 : $photos()->count(),
        ]);
    }
}
