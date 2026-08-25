<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\QuestionStateStatus;
use App\Exceptions\QuestionAlreadyAnsweredException;
use App\Exceptions\ServeExpiredException;
use App\Exceptions\SubscriptionRequiredException;
use App\Models\Badge;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Models\UserQuestionState;
use App\Models\XpTransaction;
use App\Notifications\BadgeEarned;
use App\Notifications\LevelledUp;
use App\Services\Grading\Grader;
use App\Services\Grading\GraderFactory;
use App\Services\Scoring\PointsCalculator;
use App\Support\CurrentSubscription;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Records one answer permanently and updates everything that depends on it.
 *
 * This is the write path behind "what did this student answer, and what did it
 * earn them". Everything happens in one transaction, so a student can never end up
 * with a response row but no points, or points but no progress.
 */
final class RecordAnswer
{
    public function __construct(
        private readonly GraderFactory $graders,
        private readonly PointsCalculator $points,
        private readonly ScheduleReview $scheduleReview,
        private readonly UpdateProgress $updateProgress,
        private readonly UpdateStreak $updateStreak,
        private readonly RecalculateLevel $recalculateLevel,
        private readonly EvaluateBadges $evaluateBadges,
        private readonly RollupDailyStats $rollupDailyStats,
    ) {}

    /**
     * @param  array<string, mixed>  $answer
     * @return array{
     *     response: QuestionResponse,
     *     correct_answer: array<string, mixed>,
     *     question: Question,
     *     level_up: bool,
     *     badges_earned: Collection<int, Badge>,
     *     is_revision: bool,
     * }
     */
    public function __invoke(Student $student, Question $question, array $answer, int $timeTakenMs = 0): array
    {
        $question->loadMissing('options');
        $grader = $this->graders->for($question->type);

        // ONE transaction around the read, the assertions and every write, with
        // the state row locked. Without the lock, two simultaneous submissions of
        // the same question both read `served`, both pass the checks, and both
        // score - a double-tap on a slow connection doubles the points. With it,
        // the second request waits, re-reads `correct`, and is refused.
        $outcome = DB::transaction(function () use ($student, $question, $grader, $answer, $timeTakenMs): array {
            $state = UserQuestionState::query()
                ->where('student_id', $student->id)
                ->where('question_id', $question->id)
                ->lockForUpdate()
                ->first();

            // Already retired: the bank ran dry and this came back as revision.
            // Scored like any other repeat attempt, but the question stays
            // retired - see reviseAnswer().
            if ($state?->status === QuestionStateStatus::Correct) {
                return $this->reviseAnswer($student, $question, $grader, $answer, $state);
            }

            $this->assertAnswerable($state);
            $this->assertWithinAllowance($student);

            $result = $grader->grade($question, $answer);

            // 1 for the first try, 2 for the second, and so on. A correct answer
            // scores on any attempt, but worth less each time.
            $attempt = $state->attempts + 1;
            $isScored = $result->isCorrect && $this->points->isScorable($student);

            // Two different numbers, deliberately. The server-measured window is
            // the only one scoring may look at; the client's figure is kept for
            // analytics because it alone knows how long the student spent looking.
            $serverElapsedMs = $this->serverElapsed($state->served_at);
            $timeTakenMs = $this->clampTime($timeTakenMs, $serverElapsedMs);

            $points = $this->points->points($question, $result->isCorrect, $isScored, $attempt, $serverElapsedMs);
            $xp = $this->points->xp($result->isCorrect);

            $response = $this->writeResponse(
                $student, $question, $result->normalisedAnswer, $result->isCorrect,
                $attempt, $isScored, $points, $xp, $timeTakenMs,
            );

            $this->updateStates($student, $question, $state, $result->isCorrect);
            $this->awardXp($student, $response, $xp);

            $this->updateCounters($student, $result->isCorrect, $points, $xp, $timeTakenMs);
            $this->updateQuestionStats($question, $result->isCorrect, $timeTakenMs);

            ($this->updateProgress)($student, $question, $result->isCorrect);
            ($this->updateStreak)($student);

            // Keeps the daily board live rather than waiting for a nightly pass.
            ($this->rollupDailyStats)($response);

            // Badges are evaluated last: several of them read the counters and the
            // streak this answer just moved.
            return [
                'response' => $response,
                'level_up' => ($this->recalculateLevel)($student),
                'badges_earned' => ($this->evaluateBadges)($student),
                'is_revision' => false,
            ];
        });

        // Outside the transaction, deliberately: an inbox row is worth losing if it
        // fails, an answer is not.
        $this->announce($student, $outcome['level_up'], $outcome['badges_earned']);

        return [
            ...$outcome,
            'correct_answer' => $grader->correctAnswer($question),
            'question' => $question,
        ];
    }

    /**
     * Files the good news in the account's inbox, so it survives the app being
     * closed and can be pushed to a device later.
     *
     * @param  Collection<int, Badge>  $badges
     */
    private function announce(Student $student, bool $levelledUp, Collection $badges): void
    {
        $account = $student->loadMissing('account')->account;

        if ($account === null) {
            return;
        }

        if ($levelledUp) {
            $account->notify(new LevelledUp(
                $student,
                $student->level,
                Level::forXp($student->xp_total)?->translate('title'),
            ));
        }

        foreach ($badges as $badge) {
            $account->notify(new BadgeEarned($student, $badge));
        }
    }

    /**
     * Answering a question that is already retired.
     *
     * Reached only when the student has finished the bank and ServeQuestions
     * handed one back for practice. It is recorded and scored like any other
     * repeat attempt: the student's total goes up, just by less.
     *
     * **The decay ladder is what makes this safe.** Revision continues the
     * attempt count rather than restarting it, so each pass over the same
     * question is worth less than the last - 60%, then 40%, then 25% of its
     * value for ever after, never below `min_points`. A student who has retired
     * two hundred questions can practise them as long as they like without any
     * single one becoming worth what a fresh question is worth. The daily
     * scoring cap bounds the rest.
     *
     * The one thing that does NOT happen is un-retiring: the question stays
     * `correct` whatever is answered this time. Revision is practice, not a
     * second chance to get it wrong - letting a slip here push the question
     * back onto the review ladder would have the revision pool and the review
     * ladder fighting over the same rows.
     *
     * @param  array<string, mixed>  $answer
     * @return array{response: QuestionResponse, level_up: bool, badges_earned: Collection<int, Badge>, is_revision: bool}
     */
    private function reviseAnswer(
        Student $student,
        Question $question,
        Grader $grader,
        array $answer,
        UserQuestionState $state,
    ): array {
        // Revision writes a response row now, so it has to count against a
        // lapsed family's daily allowance like every other answer.
        $this->assertWithinAllowance($student);

        $result = $grader->grade($question, $answer);

        // Continues the ladder rather than restarting it: a question answered
        // right first time is on attempt 2 the first time it is revised.
        $attempt = $state->attempts + 1;
        $isScored = $result->isCorrect && $this->points->isScorable($student);

        // A revision question is never reserved, so there is no served_at and no
        // server-measured window - which also means no speed bonus, though the
        // bonus is first-attempt-only in any case.
        $points = $this->points->points($question, $result->isCorrect, $isScored, $attempt, 0);
        $xp = $this->points->xp($result->isCorrect);

        $response = $this->writeResponse(
            $student, $question, $result->normalisedAnswer, $result->isCorrect,
            $attempt, $isScored, $points, $xp, 0,
        );

        // Only the attempt counter moves. Status, retired_at and the translation
        // group are all left exactly as they were.
        $state->forceFill([
            'attempts' => $attempt,
            'last_answered_at' => CarbonImmutable::now(),
        ])->save();

        $this->awardXp($student, $response, $xp);
        $this->updateCounters($student, $result->isCorrect, $points, $xp, 0);

        // Question stats are deliberately NOT touched. The admin's
        // question-quality report asks "do students get this right first time" -
        // folding practice repeats into it would flatter every question in the
        // bank, and the hardest ones most of all.

        ($this->updateProgress)($student, $question, $result->isCorrect);
        ($this->updateStreak)($student);
        ($this->rollupDailyStats)($response);

        return [
            'response' => $response,
            'level_up' => ($this->recalculateLevel)($student),
            'badges_earned' => ($this->evaluateBadges)($student),
            'is_revision' => true,
        ];
    }

    /**
     * A lapsed account keeps answering, just less.
     *
     * Checked here rather than on the feed on purpose: a family whose
     * subscription ran out should see the question and be told afterwards, not
     * find a paywall where a question should be. The allowance counts answers,
     * not serves, so a question handed out and abandoned costs nothing.
     *
     * It counts the WHOLE account's answers, not one child's - the allowance is
     * what the family is entitled to, and splitting it per child would hand a
     * three-child family three times the free ride.
     */
    private function assertWithinAllowance(Student $student): void
    {
        $account = $student->loadMissing('account')->account;

        if ($account === null) {
            return;
        }

        $limit = CurrentSubscription::dailyLimitFor($account);

        if ($limit === null) {
            return;   // entitled: only the ordinary scoring cap applies
        }

        $answeredToday = QuestionResponse::query()
            ->whereIn('student_id', $account->students()->select('students.id'))
            ->whereDate('answered_at', PeriodKey::day())
            ->count();

        if ($answeredToday >= $limit) {
            throw new SubscriptionRequiredException($limit);
        }
    }

    private function assertAnswerable(?UserQuestionState $state): void
    {
        if ($state === null) {
            throw new ServeExpiredException;
        }

        if ($state->status === QuestionStateStatus::Correct) {
            throw new QuestionAlreadyAnsweredException;
        }

        // A question handed out and then abandoned returns to the pool; answering
        // it after that window means the client is working from a stale feed.
        if ($state->status === QuestionStateStatus::Served && $state->served_at !== null) {
            $grace = (int) config('quiz.feed.serve_grace_minutes');

            if ($state->served_at->addMinutes($grace)->isPast()) {
                throw new ServeExpiredException;
            }
        }
    }

    /**
     * The permanent record. Note the geography and class snapshot: rankings for
     * last March must stay correct even after the student changes school or moves
     * up a class.
     *
     * @param  array<string, mixed>  $answer
     */
    private function writeResponse(
        Student $student,
        Question $question,
        array $answer,
        bool $isCorrect,
        int $attempt,
        bool $isScored,
        int $points,
        int $xp,
        int $timeTakenMs,
    ): QuestionResponse {
        return QuestionResponse::query()->create([
            'student_id' => $student->id,
            'question_id' => $question->id,
            'grade_id' => $question->grade_id,
            'subject_id' => $question->subject_id,
            'topic_id' => $question->topic_id,
            'difficulty' => $question->difficulty,

            'answer' => $answer,
            'is_correct' => $isCorrect,
            'points_awarded' => $points,
            'xp_awarded' => $xp,
            'time_taken_ms' => $timeTakenMs,
            'is_first_attempt' => $attempt === 1,
            'attempt_number' => $attempt,
            'is_scored' => $isScored,

            'student_grade_id' => $student->grade_id,
            'exam_category_id' => $student->exam_category_id,
            'school_id' => $student->school_id,
            'sub_district_id' => $student->sub_district_id,
            'district_id' => $student->district_id,
            'state_id' => $student->state_id,

            'answered_at' => now(),
        ]);
    }

    /**
     * Updates the state for every question in the translation group, so answering
     * the Malayalam version also retires the English one.
     */
    private function updateStates(Student $student, Question $question, UserQuestionState $state, bool $isCorrect): void
    {
        $now = CarbonImmutable::now();
        $attempts = $state->attempts + 1;

        $shared = $isCorrect
            ? [
                'status' => QuestionStateStatus::Correct,
                'retired_at' => $now,
                'next_review_at' => null,
            ]
            : [
                'status' => QuestionStateStatus::Wrong,
                'retired_at' => null,
                'next_review_at' => ($this->scheduleReview)($state->wrong_attempts + 1),
            ];

        foreach ($question->translationGroupIds() as $questionId) {
            $isAnswered = $questionId === $question->id;

            UserQuestionState::query()->updateOrCreate(
                ['student_id' => $student->id, 'question_id' => $questionId],
                [
                    ...$shared,
                    'served_at' => null,
                    'attempts' => $isAnswered ? $attempts : $state->attempts,
                    'wrong_attempts' => $isCorrect ? $state->wrong_attempts : $state->wrong_attempts + 1,
                    'first_answered_at' => $state->first_answered_at ?? $now,
                    'last_answered_at' => $now,
                ],
            );
        }
    }

    private function awardXp(Student $student, QuestionResponse $response, int $xp): void
    {
        if ($xp === 0) {
            return;
        }

        XpTransaction::query()->create([
            'student_id' => $student->id,
            'amount' => $xp,
            'reason' => 'answer',
            'source_type' => $response->getMorphClass(),
            'source_id' => $response->id,
        ]);
    }

    /**
     * The cached counters on the student row, which the profile screen reads.
     *
     * One statement for the counters, not five.
     *
     * `increment()` per column is an UPDATE per column - five round trips on the
     * hottest write in the app - and each one still has to be `column = column +
     * n` for two answers landing together not to lose one. `incrementEach` is
     * the same arithmetic, in one statement, and it updates the model in memory
     * as well.
     *
     * There is no `refresh()` any more. It re-read the row AND re-loaded grade,
     * school and exam category - three more queries to learn things that had not
     * changed - when the increments had already left the in-memory model correct.
     */
    private function updateCounters(Student $student, bool $isCorrect, int $points, int $xp, int $timeTakenMs): void
    {
        $student->incrementEach([
            'total_answered' => 1,
            $isCorrect ? 'total_correct' : 'total_wrong' => 1,
            'points_total' => $points,
            'xp_total' => $xp,
            'total_time_ms' => $timeTakenMs,
        ]);

        $student->forceFill([
            'accuracy' => $student->total_answered > 0
                ? round($student->total_correct / $student->total_answered * 100, 2)
                : 0,
            'last_active_at' => now(),
        ])->save();
    }

    /** Cached counters that power the admin question-quality report. */
    private function updateQuestionStats(Question $question, bool $isCorrect, int $timeTakenMs): void
    {
        $answered = $question->correct_count + $question->wrong_count;
        $average = $answered > 0
            ? (int) round((($question->avg_time_ms * $answered) + $timeTakenMs) / ($answered + 1))
            : $timeTakenMs;

        $question->increment($isCorrect ? 'correct_count' : 'wrong_count');
        $question->forceFill(['avg_time_ms' => $average])->save();
    }

    /** How long the server observed between serving the question and this answer. */
    private function serverElapsed(?CarbonImmutable $servedAt): int
    {
        return $servedAt === null
            ? 0
            : (int) $servedAt->diffInMilliseconds(CarbonImmutable::now(), absolute: true);
    }

    /**
     * The stored time: the client's figure, but never longer than the window the
     * server actually observed.
     */
    private function clampTime(int $clientMs, int $serverElapsedMs): int
    {
        $clientMs = max(0, $clientMs);

        if ($serverElapsedMs === 0) {
            return $clientMs;
        }

        return $clientMs === 0 ? $serverElapsedMs : min($clientMs, $serverElapsedMs);
    }
}
