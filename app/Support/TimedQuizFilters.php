<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Difficulty;
use App\Enums\Feature;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\Student;
use App\Models\Subject;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a student may filter a Timed Quiz by, and how those filters narrow the feed.
 *
 * Administrators choose the list: `in_timed_quiz` on a subject and on an exam
 * category. On top of that an option is offered only when there is at least one
 * question behind it for this student, so no choice opens an empty quiz on a
 * child who has never played.
 */
final class TimedQuizFilters
{
    /**
     * @return array{
     *     subjects: Collection<int, Subject>,
     *     exam_categories: Collection<int, ExamCategory>,
     *     types: list<QuestionType>,
     *     difficulties: list<Difficulty>,
     * }
     */
    public static function optionsFor(Student $student): array
    {
        $account = $student->loadMissing('account')->account;
        $allows = fn (Feature $feature): bool => $account !== null && CurrentSubscription::allows($account, $feature);

        $available = fn (): Builder => Question::query()
            ->availableTo($student, $allows(Feature::PremiumQuestions))
            ->where(self::listedSubjects());

        $types = $available()->distinct()->pluck('questions.type')->all();
        $difficulties = $available()->distinct()->pluck('questions.difficulty')->all();

        return [
            // Each filter is its own plan feature, the same rule as the feed.
            'subjects' => $allows(Feature::SubjectPractice)
                ? Subject::query()->active()
                    ->inExamCategory($student->exam_category_id)
                    ->where('in_timed_quiz', true)
                    ->whereIn('id', $available()->select('questions.subject_id'))
                    ->with('media')
                    ->ordered()
                    ->get()
                : new Collection,

            // Only ever the student's own category: nothing else can be served to
            // them (docs/exam-tracks-plan.md). Kept as a list, because app builds
            // read it as one; asking every other category was a query each for
            // an answer that is always no.
            'exam_categories' => ExamCategory::query()->active()
                ->whereKey($student->exam_category_id ?? ExamCategory::defaultId())
                ->where('in_timed_quiz', true)
                ->get()
                ->filter(fn (ExamCategory $category): bool => $available()->forExamCategory($category->id)->exists())
                ->values(),

            'types' => array_values(array_filter(
                QuestionType::cases(),
                fn (QuestionType $type): bool => in_array($type, $types, true)
                    && $allows($type === QuestionType::ImageIdentify ? Feature::PhotoQuiz : Feature::TypeQuiz),
            )),

            'difficulties' => array_values(array_filter(
                Difficulty::cases(),
                fn (Difficulty $difficulty): bool => in_array($difficulty, $difficulties, true),
            )),
        ];
    }

    /**
     * The condition a timed run adds to the feed.
     *
     * Always leaves out subjects an administrator has unlisted, so "All subjects"
     * means all the listed ones.
     */
    public static function narrow(?int $examCategoryId, ?Difficulty $difficulty): Closure
    {
        return static function (Builder $query) use ($examCategoryId, $difficulty): void {
            $query->where(self::listedSubjects());

            if ($examCategoryId !== null) {
                /** @var Builder<Question> $query */
                $query->forExamCategory($examCategoryId);
            }

            if ($difficulty !== null) {
                $query->where('questions.difficulty', $difficulty);
            }
        };
    }

    private static function listedSubjects(): Closure
    {
        return static fn (Builder $q) => $q->whereIn(
            'questions.subject_id',
            Subject::query()->where('in_timed_quiz', true)->select('id'),
        );
    }
}
