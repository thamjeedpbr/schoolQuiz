<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\QuestionStateStatus;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Models\UserQuestionState;
use App\Support\CurrentSubscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Hands a student the questions of one group, and reserves them.
 *
 * The feed and a group differ in what they choose, not in what happens next: the
 * questions come back through the same FeedQuestionResource and are answered
 * through the same `POST /answers`, so scoring, the attempt-decay ladder, streaks
 * and every leaderboard behave identically. A group changes which questions are
 * asked and what is shown above them - nothing else.
 *
 * Two rules carried over from the feed rather than reinvented:
 *
 * - A question already answered correctly is not handed back. Retirement is per
 *   student and permanent, and re-opening a passage must not undo it.
 * - Premium questions are absent for a family whose plan does not include them,
 *   rather than served and then refused.
 */
final class ServeGroupQuestions
{
    /**
     * The questions this student still has to answer in this group, in order.
     *
     * @return Collection<int, Question>
     */
    public function __invoke(Student $student, QuestionGroup $group): Collection
    {
        $questions = $this->remaining($student, $group)->get();

        if ($questions->isNotEmpty()) {
            $this->reserve($student, $questions);
        }

        return $questions;
    }

    /**
     * The same, for a special day played five at a time: only the questions of
     * the set the child is on are handed out - and reserved, so a set that has
     * not opened yet cannot be answered early. See GroupSets, which chooses them.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Question>
     */
    public function only(Student $student, QuestionGroup $group, array $ids): Collection
    {
        $questions = $this->remaining($student, $group)->whereIn('questions.id', $ids)->get();

        if ($questions->isNotEmpty()) {
            $this->reserve($student, $questions);
        }

        return $questions;
    }

    /**
     * How far through the group this student is, for the progress line.
     *
     * @return array{total: int, answered: int, remaining: int}
     */
    public function progress(Student $student, QuestionGroup $group): array
    {
        $total = $this->servable($student, $group)->count();
        $remaining = $this->remaining($student, $group)->count();

        return [
            'total' => $total,
            'answered' => $total - $remaining,
            'remaining' => $remaining,
        ];
    }

    /**
     * Every question in the group this student is eligible for at all.
     *
     * @return Builder<Question>
     */
    public function servable(Student $student, QuestionGroup $group): Builder
    {
        return $this->eligible($group->questions()
            ->getQuery()
            // getQuery() drops the select the relation would have added on its
            // way to get(), which leaves `id` ambiguous across the join and
            // resolving to the PIVOT's id - so every question came back wearing
            // the wrong primary key and reservation blew up on the foreign key.
            ->select('questions.*'), $student);
    }

    /**
     * Which questions of a set a student may be asked, whichever query they come from.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>
     */
    public function eligible(Builder $query, Student $student): Builder
    {
        return $query
            ->servable()
            // Belt and braces, as with the medium below: a question filed in
            // another category's group is not served rather than leaking across.
            ->inExamCategory($student->exam_category_id)
            // A group is written in one medium and so are its questions. Filtering
            // again is belt and braces: a question added to the wrong group is
            // silently not served rather than shown to a child who cannot read it.
            ->where(fn (Builder $q) => $q
                ->whereNull('questions.medium')
                ->orWhere('questions.medium', $student->medium_preference))
            ->when(
                ! $this->allowsPremium($student),
                fn (Builder $q) => $q->where('questions.is_premium', false),
            );
    }

    /**
     * Those they have not yet answered correctly.
     *
     * @return Builder<Question>
     */
    private function remaining(Student $student, QuestionGroup $group): Builder
    {
        return $this->servable($student, $group)
            ->with('options')
            ->whereDoesntHave('studentStates', fn (Builder $q) => $q
                ->where('student_id', $student->id)
                ->where('status', QuestionStateStatus::Correct));
    }

    /**
     * Marks each question as handed out, so RecordAnswer will accept an answer
     * for it - the same reservation the feed makes, for the same reason.
     *
     * updateOrCreate is safe here only because the caller has already excluded
     * anything retired: writing `served` over a `correct` row would un-retire a
     * question the student has finished with, and hand back full-value points on
     * a second pass through the same passage.
     *
     * @param  Collection<int, Question>  $questions
     */
    private function reserve(Student $student, Collection $questions): void
    {
        $now = now();

        DB::transaction(function () use ($student, $questions, $now): void {
            foreach ($questions as $question) {
                UserQuestionState::query()->updateOrCreate(
                    ['student_id' => $student->id, 'question_id' => $question->id],
                    ['status' => QuestionStateStatus::Served, 'served_at' => $now],
                );
            }

            Question::query()->whereIn('id', $questions->pluck('id'))->increment('served_count');
        });
    }

    private function allowsPremium(Student $student): bool
    {
        return CurrentSubscription::allowsPremium($student);
    }
}
