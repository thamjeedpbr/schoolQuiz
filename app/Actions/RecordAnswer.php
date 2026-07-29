<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\QuestionStateStatus;
use App\Exceptions\QuestionAlreadyAnsweredException;
use App\Exceptions\ServeExpiredException;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\StudentProfile;
use App\Models\User;
use App\Models\UserQuestionState;
use App\Models\XpTransaction;
use App\Services\Grading\GraderFactory;
use App\Services\Scoring\PointsCalculator;
use Carbon\CarbonImmutable;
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
     *     badges_earned: \Illuminate\Support\Collection<int, \App\Models\Badge>,
     * }
     */
    public function __invoke(User $user, Question $question, array $answer, int $timeTakenMs = 0): array
    {
        $state = UserQuestionState::query()
            ->where('user_id', $user->id)
            ->where('question_id', $question->id)
            ->first();

        $this->assertAnswerable($state);

        $question->loadMissing('options');
        $grader = $this->graders->for($question->type);
        $result = $grader->grade($question, $answer);

        // 1 for the first try, 2 for the second, and so on. A correct answer scores
        // on any attempt, but worth less each time.
        $attempt = $state->attempts + 1;
        $isScored = $result->isCorrect && $this->points->isScorable($user);

        // Two different numbers, deliberately. The server-measured window is the
        // only one scoring may look at; the client's figure is kept for analytics
        // because it alone knows how long the student spent looking at the question.
        $serverElapsedMs = $this->serverElapsed($state->served_at);
        $timeTakenMs = $this->clampTime($timeTakenMs, $serverElapsedMs);

        $points = $this->points->points($question, $result->isCorrect, $isScored, $attempt, $serverElapsedMs);
        $xp = $this->points->xp($result->isCorrect);

        // One transaction, one path. Every consequence of an answer happens here,
        // so a student can never end up with points but no progress, or a badge
        // awarded against a response that was rolled back.
        $outcome = DB::transaction(function () use (
            $user, $question, $state, $result, $attempt, $isScored, $points, $xp, $timeTakenMs
        ): array {
            $response = $this->writeResponse(
                $user, $question, $result->normalisedAnswer, $result->isCorrect,
                $attempt, $isScored, $points, $xp, $timeTakenMs,
            );

            $this->updateStates($user, $question, $state, $result->isCorrect);
            $this->awardXp($user, $response, $xp);

            $profile = $this->updateProfile($user, $result->isCorrect, $points, $xp, $timeTakenMs);
            $this->updateQuestionStats($question, $result->isCorrect, $timeTakenMs);

            ($this->updateProgress)($user, $question, $result->isCorrect);
            ($this->updateStreak)($profile);

            // Keeps the daily board live rather than waiting for a nightly pass.
            ($this->rollupDailyStats)($response);

            // Badges are evaluated last: several of them read the counters and the
            // streak this answer just moved.
            return [
                'response' => $response,
                'level_up' => ($this->recalculateLevel)($profile),
                'badges_earned' => ($this->evaluateBadges)($user),
            ];
        });

        return [
            ...$outcome,
            'correct_answer' => $grader->correctAnswer($question),
            'question' => $question,
        ];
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
        User $user,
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
            'user_id' => $user->id,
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

            'user_grade_id' => $user->grade_id,
            'exam_category_id' => $user->exam_category_id,
            'school_id' => $user->school_id,
            'sub_district_id' => $user->sub_district_id,
            'district_id' => $user->district_id,
            'state_id' => $user->state_id,

            'answered_at' => now(),
        ]);
    }

    /**
     * Updates the state for every question in the translation group, so answering
     * the Malayalam version also retires the English one.
     */
    private function updateStates(User $user, Question $question, UserQuestionState $state, bool $isCorrect): void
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
                ['user_id' => $user->id, 'question_id' => $questionId],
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

    private function awardXp(User $user, QuestionResponse $response, int $xp): void
    {
        if ($xp === 0) {
            return;
        }

        XpTransaction::query()->create([
            'user_id' => $user->id,
            'amount' => $xp,
            'reason' => 'answer',
            'source_type' => $response->getMorphClass(),
            'source_id' => $response->id,
        ]);
    }

    private function updateProfile(User $user, bool $isCorrect, int $points, int $xp, int $timeTakenMs): StudentProfile
    {
        $profile = $user->profile()->firstOrCreate([]);

        $profile->increment('total_answered');
        $profile->increment($isCorrect ? 'total_correct' : 'total_wrong');
        $profile->increment('points_total', $points);
        $profile->increment('xp_total', $xp);
        $profile->increment('total_time_ms', $timeTakenMs);

        $profile->refresh();

        $profile->forceFill([
            'accuracy' => $profile->total_answered > 0
                ? round($profile->total_correct / $profile->total_answered * 100, 2)
                : 0,
        ])->save();

        return $profile;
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
