<?php

declare(strict_types=1);

namespace App\Services\DailyQuiz;

use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\Grade;
use App\Models\Question;
use App\Support\DailyQuizRules;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The questions a daily quiz may be built from. ResolveDailyQuiz picks from
 * these and the panel's Daily quiz screen counts them, so the two cannot differ.
 */
final class DailyQuizPool
{
    /**
     * Everything any child of this category and medium could be given.
     *
     * @return Builder<Question>
     */
    public function query(?int $categoryId, Medium $medium, DailyQuizRules $rules): Builder
    {
        return Question::query()
            ->servable()
            ->inExamCategory($categoryId)
            ->where(fn (Builder $q) => $q
                ->whereNull('questions.medium')
                ->orWhere('questions.medium', $medium))
            ->whereNotIn('questions.subject_id', $rules->excludedSubjectIds)
            ->whereIn('questions.difficulty', $rules->difficulties)
            ->whereIn('questions.type', $rules->photo
                ? [...$rules->types, QuestionType::ImageIdentify->value]
                : $rules->types)
            ->when(! $rules->groupOnly, fn (Builder $q) => $q->where('questions.is_general', true))
            ->when(! $rules->premium, fn (Builder $q) => $q->where('questions.is_premium', false))
            ->when(! $rules->levelPinned, fn (Builder $q) => $q->whereNull('questions.level_id'))
            ->when(! $rules->photo, fn (Builder $q) => $q
                ->whereDoesntHave('media', fn (Builder $q) => $q->where('collection_name', Question::IMAGE)));
    }

    /**
     * The class filters for one class, in the order they are drawn from: each
     * one fills whatever the ones before it left short.
     *
     * @return list<callable(Builder<Question>): Builder<Question>>
     */
    public function classSteps(?int $gradeId, DailyQuizRules $rules): array
    {
        // A category without classes: the whole pool in one step.
        if ($gradeId === null) {
            return [$this->step(static fn (Builder $q) => $q)];
        }

        $steps = [$this->step(fn (Builder $q) => $q->where('questions.grade_id', $gradeId))];

        if ($rules->classes === DailyQuizRules::CLASSES_OWN_ONLY) {
            return $steps;
        }

        $number = (int) Grade::query()->whereKey($gradeId)->value('number');
        $lower = Grade::query()->where('is_active', true)->where('number', '<', $number)->pluck('id');

        $steps[] = $this->step(fn (Builder $q) => $q->where(fn (Builder $q) => $q
            ->whereIn('questions.grade_id', $lower)
            ->orWhereNull('questions.grade_id')));

        if ($rules->classes === DailyQuizRules::CLASSES_ANY) {
            $higher = Grade::query()->where('is_active', true)->where('number', '>', $number)->pluck('id');

            $steps[] = $this->step(fn (Builder $q) => $q->whereIn('questions.grade_id', $higher));
        }

        return $steps;
    }

    /**
     * @param  Closure(Builder<Question>): mixed  $filter
     * @return Closure(Builder<Question>): Builder<Question>
     */
    private function step(Closure $filter): Closure
    {
        return static function (Builder $query) use ($filter): Builder {
            $filter($query);

            return $query;
        };
    }
}
