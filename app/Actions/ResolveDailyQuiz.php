<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\NoDailyQuizException;
use App\Models\DailyQuiz;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\Student;
use App\Services\DailyQuiz\DailyQuizPool;
use App\Support\DailyQuizRules;
use App\Support\PeriodKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Today's daily quiz for a student's class and medium - found, or built.
 *
 * The first student of a class to open the quiz on a given day builds the set;
 * everyone after that, in the same class and medium, gets exactly the same
 * questions in the same order. The unique index on (date, grade, medium) is
 * what makes that true under concurrency: two children opening it at the same
 * moment both try to insert, one wins, and the other reads the winner's set.
 *
 * What goes in:
 *
 * - **Nothing student-specific** - not what this child has retired, their level
 *   or their plan, or the set would differ between children.
 * - **What the category's rules allow** (DailyQuizRules, set in the panel):
 *   subjects, difficulties, types, and whether premium, level-pinned, group-only
 *   and photo questions count. By default none of those four do.
 * - **The child's own class first**, then whatever classes the rules allow.
 * - **A spread of subjects**, taken in turn, then ordered easy to hard.
 */
final class ResolveDailyQuiz
{
    public function __construct(private readonly DailyQuizPool $pool) {}

    /** @throws NoDailyQuizException */
    public function __invoke(Student $student): DailyQuiz
    {
        // One set a day, whatever else changes: a child who has started today's
        // quiz keeps it, so switching class or medium does not open a second.
        $started = $this->startedToday($student);

        if ($started !== null) {
            return $started;
        }

        // A category without classes (PSC, CAT) has one set a day for everyone
        // in it; a category with classes needs the class to pick one.
        $usesClasses = $student->classLimit() !== null;

        if ($usesClasses && $student->grade_id === null) {
            throw new NoDailyQuizException;
        }

        $key = [
            'date' => PeriodKey::day(),
            // One set per category: an LSS class 4 and a USS class 4 (should a
            // category ever share a class) never get each other's questions.
            'exam_category_id' => $student->exam_category_id ?? ExamCategory::defaultId(),
            'grade_id' => $usesClasses ? $student->grade_id : null,
            'medium' => $student->medium_preference,
        ];

        $existing = $this->find($key);

        if ($existing !== null) {
            return $existing;
        }

        $questions = $this->pick($student);

        if ($questions->isEmpty()) {
            throw new NoDailyQuizException;
        }

        try {
            return DB::transaction(function () use ($key, $questions): DailyQuiz {
                $quiz = DailyQuiz::query()->create($key);

                $quiz->questions()->sync(
                    $questions->values()
                        ->mapWithKeys(fn (Question $q, int $i): array => [$q->id => ['position' => $i]])
                        ->all(),
                );

                return $quiz;
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody else in the class built it a moment ago. Theirs is the set.
            return $this->find($key) ?? throw new NoDailyQuizException;
        }
    }

    /** The set this student has already answered from today, if any. */
    private function startedToday(Student $student): ?DailyQuiz
    {
        return DailyQuiz::query()
            ->whereDate('date', PeriodKey::day())
            ->whereHas('answers', fn (Builder $q) => $q->where('student_id', $student->id))
            ->oldest('id')
            ->first();
    }

    /** @param  array<string, mixed>  $key */
    private function find(array $key): ?DailyQuiz
    {
        return DailyQuiz::query()
            ->whereDate('date', $key['date'])
            ->where('exam_category_id', $key['exam_category_id'])
            // grade_key: the class, or 0 for a category without classes.
            ->where('grade_key', $key['grade_id'] ?? 0)
            ->where('medium', $key['medium'])
            ->first();
    }

    /** @return Collection<int, Question> */
    private function pick(Student $student): Collection
    {
        $categoryId = $student->exam_category_id ?? ExamCategory::defaultId();
        $rules = DailyQuizRules::forCategory($categoryId);
        $pool = fn (): Builder => $this->pool->query($categoryId, $student->medium_preference, $rules);

        $steps = $this->pool->classSteps(
            $student->classLimit() === null ? null : (int) $student->grade_id,
            $rules,
        );

        $picked = new Collection;

        foreach ($steps as $step) {
            $picked = $picked->merge($this->spread(
                $step($pool())->whereNotIn('questions.id', $picked->pluck('id')),
                $rules->size - $picked->count(),
            ));
        }

        return $picked
            ->sortBy(static fn (Question $q): int => $q->difficulty->level())
            ->values();
    }

    /**
     * Up to `$limit` questions, taking one subject at a time in turn so a set
     * is not ten maths questions because the bank happens to be mostly maths.
     *
     * @param  Builder<Question>  $query
     * @return Collection<int, Question>
     */
    private function spread(Builder $query, int $limit): Collection
    {
        if ($limit < 1) {
            return new Collection;
        }

        // A random sample a few times the size needed is plenty to spread from,
        // and keeps this off a full-table shuffle of the bank.
        $candidates = $query->inRandomOrder()->limit($limit * 5)->get();

        $bySubject = $candidates->groupBy('subject_id')->map->values();
        $picked = new Collection;

        for ($round = 0; $picked->count() < $limit; $round++) {
            $took = false;

            foreach ($bySubject as $questions) {
                if ($picked->count() >= $limit) {
                    break;
                }

                if (isset($questions[$round])) {
                    $picked->push($questions[$round]);
                    $took = true;
                }
            }

            if (! $took) {
                break;
            }
        }

        return $picked;
    }
}
