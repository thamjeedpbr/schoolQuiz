<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Difficulty;
use App\Enums\QuestionStateStatus;
use App\Enums\QuestionType;
use App\Exceptions\NoQuestionsAvailableException;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\Student;
use App\Models\UserQuestionState;
use App\Models\UserSubjectProgress;
use App\Support\CurrentSubscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Picks the next question for a student.
 *
 * One at a time by default (config('quiz.feed.default_limit')); the batching is still
 * here because the limit is configuration, not a rewrite.
 *
 * The rules, in order of priority:
 *   - only active questions, only the student's medium, only classes <= theirs
 *   - never a question they have already answered correctly
 *   - questions they got wrong come back once their review time has passed
 *   - the rest come from their current difficulty band, easy -> hard
 *
 * `$subjectId` and `$type` narrow the pool and nothing else. Both are honoured
 * everywhere or nowhere: a filter the review path ignored would answer "Fill in
 * the blanks" with a multiple-choice question the moment a review fell due,
 * which is exactly the sort of thing nobody notices until a child does.
 */
final class ServeQuestions
{
    /**
     * The level row id behind each student's level NUMBER, keyed by student.
     *
     * Keyed rather than a single value: one instance of this action can serve
     * more than one student - a queued job, a console command, a test - and a
     * shared memo handed the second student the first one's level, which meant
     * being served content pinned to a level they are not on.
     *
     * @var array<int, int|null>
     */
    private array $levelIds = [];

    /** @return Collection<int, Question> */
    public function __invoke(
        Student $student,
        ?int $subjectId = null,
        ?int $limit = null,
        ?QuestionType $type = null,
    ): Collection {
        $limit = min($limit ?? (int) config('quiz.feed.default_limit'), (int) config('quiz.feed.max_limit'));

        $reviews = $this->dueReviews($student, $subjectId, $this->reviewSlots($student, $limit), $type);
        $fresh = $this->fresh($student, $subjectId, $limit - $reviews->count(), $reviews->pluck('id')->all(), $type);

        $questions = $reviews->merge($fresh);

        // Nothing new left, and it was not this turn's review slot: fall back to a
        // due review rather than telling a student with a backlog they are done.
        if ($questions->isEmpty()) {
            $questions = $this->dueReviews($student, $subjectId, $limit, $type);
        }

        // Everything answered. Rather than a dead end, hand back questions they
        // have already retired, at random - practice a child can keep doing.
        if ($questions->isEmpty() && config('quiz.feed.revise_when_exhausted')) {
            $revision = $this->revision($student, $subjectId, $limit, $type);

            if ($revision->isNotEmpty()) {
                // NOT reserved: a revision serve must not touch the state row, or
                // the question would stop being retired and re-enter the ordinary
                // feed as though it had never been answered.
                return $revision;
            }
        }

        if ($questions->isEmpty()) {
            throw new NoQuestionsAvailableException($this->nextReviewAt($student, $subjectId));
        }

        $this->reserve($student, $questions);

        // Easy first, whatever mix of review and fresh questions came back.
        return $questions
            ->sortBy(static fn (Question $q): int => $q->difficulty->level())
            ->values();
    }

    /**
     * How many of this batch may be questions the student previously got wrong.
     *
     * Serving one question at a time, a straight ratio would round to nothing, and
     * always taking a review would mean a student with a backlog never sees
     * anything new. So the turn rotates: roughly every third question is a review,
     * decided from how many the student has answered so far - deterministic, and no
     * extra state to keep.
     */
    private function reviewSlots(Student $student, int $limit): int
    {
        $ratio = (float) config('quiz.feed.review_ratio');
        $slots = (int) floor($limit * $ratio);

        if ($slots >= 1) {
            return $slots;
        }

        $everyNth = max(2, (int) round(1 / max($ratio, 0.01)));

        return $student->total_answered > 0 && $student->total_answered % $everyNth === 0 ? 1 : 0;
    }

    /**
     * Questions answered wrongly whose review time has arrived, oldest due first.
     *
     * @return Collection<int, Question>
     */
    private function dueReviews(Student $student, ?int $subjectId, int $limit, ?QuestionType $type = null): Collection
    {
        if ($limit < 1) {
            return new Collection;
        }

        /*
         * Joined rather than "read the oldest few due ids, then filter them".
         *
         * That older shape took the 3 oldest due rows and ran them through the
         * pool, which quietly starved reviews the moment a student had a few due
         * questions they can no longer be served. Level pinning made that a real
         * category rather than a transient one: a question pinned to level 3 is
         * unreachable forever once the student reaches level 4, so those rows sat
         * at the head of the due list permanently and an eligible review behind
         * them was never found. Letting the database order the ELIGIBLE rows
         * removes the guess entirely.
         *
         * select('questions.*') because the join makes a bare `id` ambiguous, and
         * it would otherwise resolve to the state row's id.
         */
        return $this->pool($student, $subjectId, $type)
            ->select('questions.*')
            ->join('student_question_states as due', function (JoinClause $join) use ($student): void {
                $join->on('due.question_id', '=', 'questions.id')
                    ->where('due.student_id', '=', $student->id)
                    ->where('due.status', '=', QuestionStateStatus::Wrong->value)
                    ->whereNotNull('due.next_review_at')
                    ->where('due.next_review_at', '<=', now());
            })
            ->orderBy('due.next_review_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Unseen questions from the student's current band, walking up the ladder when
     * a band is exhausted so the feed does not dead-end while content remains.
     *
     * @param  list<int>  $exclude
     * @return Collection<int, Question>
     */
    private function fresh(Student $student, ?int $subjectId, int $limit, array $exclude, ?QuestionType $type = null): Collection
    {
        if ($limit < 1) {
            return new Collection;
        }

        $bands = $this->bandLadder($student, $subjectId);
        $picked = new Collection;

        foreach ($bands as $band) {
            $remaining = $limit - $picked->count();

            if ($remaining < 1) {
                break;
            }

            $picked = $picked->merge(
                $this->pool($student, $subjectId, $type)
                    ->whereDoesntHave('studentStates', fn (Builder $q) => $q->where('student_id', $student->id))
                    ->whereNotIn('questions.id', [...$exclude, ...$picked->pluck('id')->all()])
                    ->where('questions.difficulty', $band)
                    ->inRandomOrder()
                    ->limit($remaining)
                    ->get()
            );
        }

        return $picked;
    }

    /**
     * The student's band first, then harder ones, then easier - so a student who
     * has cleared everything at their level keeps going rather than being told the
     * subject is finished.
     *
     * @return list<Difficulty>
     */
    private function bandLadder(Student $student, ?int $subjectId): array
    {
        $current = $subjectId === null
            ? Difficulty::Easy
            : UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->where('subject_id', $subjectId)
                ->value('current_difficulty') ?? Difficulty::Easy;

        $current = $current instanceof Difficulty ? $current : Difficulty::from((string) $current);

        $ladder = [$current];

        for ($band = $current->next(); $band !== null; $band = $band->next()) {
            $ladder[] = $band;
        }

        for ($band = $current->previous(); $band !== null; $band = $band->previous()) {
            $ladder[] = $band;
        }

        return $ladder;
    }

    /**
     * Everything a student of this class and medium is eligible for, before the
     * seen/unseen filtering.
     *
     * @return Builder<Question>
     */
    private function pool(Student $student, ?int $subjectId, ?QuestionType $type = null): Builder
    {
        $gradeIds = Grade::query()
            ->active()
            ->where('number', '<=', $student->grade_id === null ? 0 : $student->grade->number)
            ->pluck('id');

        return Question::query()
            ->with('options')
            ->servable()
            // Their own language, plus questions with no language in them at
            // all - "7 x 8 = ?" reads the same to both children, and null
            // here means "any medium", not missing data.
            ->where(fn (Builder $q) => $q
                ->whereNull('questions.medium')
                ->orWhere('questions.medium', $student->medium_preference))
            // Classes up to the student's own, PLUS questions pitched at no
            // class in particular - general knowledge and reasoning suit any
            // child, and null here means "any class", not missing data.
            ->where(fn (Builder $q) => $q
                ->whereIn('questions.grade_id', $gradeIds)
                ->orWhereNull('questions.grade_id'))
            // Premium questions are simply absent from the pool for a family
            // whose plan does not include them - never served and then blocked.
            ->when(! $this->allowsPremium($student), fn (Builder $q) => $q->where('questions.is_premium', false))
            // Questions written for a group and nothing else. "What was the boy
            // carrying?" is unanswerable served cold between two maths questions,
            // so it is absent from the feed rather than merely unlikely.
            ->where('questions.is_general', true)
            // Questions pinned to an XP level, which only that level sees.
            ->where(fn (Builder $q) => $q
                ->whereNull('questions.level_id')
                ->orWhere('questions.level_id', $this->levelId($student)))
            ->when($subjectId !== null, fn (Builder $q) => $q->where('questions.subject_id', $subjectId))
            ->when($type !== null, fn (Builder $q) => $q->where('questions.type', $type))
            // Never re-serve anything already retired for this student, including
            // the other-medium twin of a question they answered.
            ->whereDoesntHave('studentStates', fn (Builder $q) => $q
                ->where('student_id', $student->id)
                ->where('status', QuestionStateStatus::Correct))
            // Nor anything currently reserved and still inside its grace window.
            ->whereDoesntHave('studentStates', fn (Builder $q) => $q
                ->where('student_id', $student->id)
                ->where('status', QuestionStateStatus::Served)
                ->where('served_at', '>', now()->subMinutes((int) config('quiz.feed.serve_grace_minutes'))));
    }

    /**
     * Questions this student has already answered correctly, at random.
     *
     * Marked so the rest of the system can tell: FeedQuestionResource passes the
     * flag to the app, and RecordAnswer grades a revision answer without scoring
     * it or disturbing the retirement. A bank of two hundred questions must not
     * become a two-hundred-point-per-loop farm.
     *
     * @return Collection<int, Question>
     */
    private function revision(Student $student, ?int $subjectId, int $limit, ?QuestionType $type = null): Collection
    {
        $questions = Question::query()
            ->with('options')
            ->servable()
            // Their own language, plus questions with no language in them at
            // all - "7 x 8 = ?" reads the same to both children, and null
            // here means "any medium", not missing data.
            ->where(fn (Builder $q) => $q
                ->whereNull('medium')
                ->orWhere('medium', $student->medium_preference))
            ->when(! $this->allowsPremium($student), fn (Builder $q) => $q->where('is_premium', false))
            // Repeated from pool() rather than shared, because this query is
            // deliberately not pool(): it wants the retired questions pool()
            // excludes. Missing it here would leak group-only questions back into
            // the feed the moment the bank ran dry - the one path where a
            // question a student HAS answered comes round again.
            ->where('is_general', true)
            // Questions pinned to an XP level, which only that level sees.
            ->where(fn (Builder $q) => $q
                ->whereNull('level_id')
                ->orWhere('level_id', $this->levelId($student)))
            ->when($subjectId !== null, fn (Builder $q) => $q->where('subject_id', $subjectId))
            ->when($type !== null, fn (Builder $q) => $q->where('type', $type))
            ->whereHas('studentStates', fn (Builder $q) => $q
                ->where('student_id', $student->id)
                ->where('status', QuestionStateStatus::Correct))
            ->inRandomOrder()
            ->limit($limit)
            ->get();

        return $questions->each(fn (Question $question) => $question->setAttribute('is_revision', true));
    }

    /**
     * The id of the level this student is on right now, or null if the curve has
     * no row for it.
     *
     * `students.level` holds the level NUMBER, while a question points at a
     * `levels` row - so the two are matched through here rather than compared
     * directly. Resolved once per serve and reused by both queries: an equality
     * on an indexed column beats a `whereHas` on every candidate row.
     *
     * Null is the honest answer when no level matches, and it makes the feed fall
     * back to level-less questions only - which is right, because a level that
     * does not exist cannot have content pinned to it.
     */
    private function levelId(Student $student): ?int
    {
        // array_key_exists, not ??=: "no level row for this number" is a real
        // answer worth remembering, and ?? would re-query for it every time.
        if (! array_key_exists($student->id, $this->levelIds)) {
            $this->levelIds[$student->id] = Level::query()
                ->where('level_number', $student->level)
                ->value('id');
        }

        return $this->levelIds[$student->id];
    }

    /** Whether this student's account may be served `is_premium` questions. */
    private function allowsPremium(Student $student): bool
    {
        $account = $student->loadMissing('account')->account;

        return $account !== null && CurrentSubscription::allowsPremium($account);
    }

    /**
     * Marks each question as handed out, so two concurrent requests cannot be given
     * the same question. ReleaseStaleServes returns abandoned ones to the pool.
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

    /** When the student's next review falls due, for the empty-pool message. */
    private function nextReviewAt(Student $student, ?int $subjectId): ?string
    {
        return UserQuestionState::query()
            ->where('student_id', $student->id)
            ->where('status', QuestionStateStatus::Wrong)
            ->whereNotNull('next_review_at')
            ->when($subjectId !== null, fn (Builder $q) => $q->whereHas(
                'question',
                fn (Builder $inner) => $inner->where('subject_id', $subjectId),
            ))
            ->orderBy('next_review_at')
            ->value('next_review_at')?->toIso8601String();
    }
}
