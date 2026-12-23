<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\QuestionType;
use App\Exceptions\NoDailyQuizException;
use App\Models\DailyQuiz;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Student;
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
 * What goes in, and why it differs from the feed:
 *
 * - **Nothing student-specific.** The feed filters on what THIS child has
 *   retired, their level and their family's plan. A shared set cannot, so
 *   premium questions and questions pinned to a level are left out entirely -
 *   including them would make the set different for different children.
 * - **The child's own class first.** A Class 3 set is Class 3 questions,
 *   topped up from lower classes and class-less questions only if Class 3 has
 *   fewer than the set size.
 * - **A spread of subjects**, taken in turn, then ordered easy to hard.
 * - Group-only questions (`is_general` false) are left out, as in the feed.
 * - **No photo questions** - neither the image-identification type nor any
 *   other question with a picture attached. Photo Quiz is its own mode.
 */
final class ResolveDailyQuiz
{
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
        $size = (int) config('quiz.daily_quiz.size');
        // A category without classes: the whole category's pool, no class first.
        if ($student->classLimit() === null) {
            return $this->spread($this->pool($student), $size)
                ->sortBy(static fn (Question $q): int => $q->difficulty->level())
                ->values();
        }

        $gradeNumber = (int) $student->loadMissing('grade')->grade?->number;

        // Their own class first.
        $picked = $this->spread(
            $this->pool($student)->where('questions.grade_id', $student->grade_id),
            $size,
        );

        // Topped up from the classes below and from class-less questions.
        if ($picked->count() < $size) {
            $lower = Grade::query()
                ->where('is_active', true)
                ->where('number', '<', $gradeNumber)
                ->pluck('id');

            $picked = $picked->merge($this->spread(
                $this->pool($student)
                    ->whereNotIn('questions.id', $picked->pluck('id'))
                    ->where(fn (Builder $q) => $q
                        ->whereIn('questions.grade_id', $lower)
                        ->orWhereNull('questions.grade_id')),
                $size - $picked->count(),
            ));
        }

        return $picked
            ->sortBy(static fn (Question $q): int => $q->difficulty->level())
            ->values();
    }

    /**
     * Everything any child of this class and medium could be given.
     *
     * @return Builder<Question>
     */
    private function pool(Student $student): Builder
    {
        return Question::query()
            ->servable()
            ->inExamCategory($student->exam_category_id)
            ->where(fn (Builder $q) => $q
                ->whereNull('questions.medium')
                ->orWhere('questions.medium', $student->medium_preference))
            ->where('questions.is_general', true)
            ->where('questions.is_premium', false)
            ->whereNull('questions.level_id')
            ->where('questions.type', '!=', QuestionType::ImageIdentify)
            ->whereDoesntHave('media', fn (Builder $q) => $q->where('collection_name', Question::IMAGE));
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
