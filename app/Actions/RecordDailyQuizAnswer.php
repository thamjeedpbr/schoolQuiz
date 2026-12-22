<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\DailyQuizAlreadyAnsweredException;
use App\Exceptions\NotInDailyQuizException;
use App\Models\Badge;
use App\Models\DailyQuiz;
use App\Models\DailyQuizAnswer;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Services\Grading\GraderFactory;
use App\Services\Scoring\PointsCalculator;
use App\Services\Scoring\XpCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Records one answer to today's daily quiz.
 *
 * Each question in the set is answered once, right or wrong - that is what
 * makes it a daily event rather than more feed. A right answer earns its
 * ordinary first-attempt value times `quiz.daily_quiz.points_multiplier`.
 *
 * The answer is written to `question_responses` like any other, so points,
 * levels, streaks, progress, badges and every leaderboard include it, and it
 * spends the daily scoring cap like any other. It does NOT spend the lapsed
 * family's answer allowance - see AssertAnswerAllowance.
 *
 * What it deliberately leaves alone is `student_question_states`. A daily
 * question is shared by the whole class, so answering it must not retire the
 * question from the child's own feed or put it on their review ladder - the
 * feed stays exactly as it would have been.
 */
final class RecordDailyQuizAnswer
{
    public function __construct(
        private readonly GraderFactory $graders,
        private readonly PointsCalculator $points,
        private readonly XpCalculator $xp,
        private readonly RecordAnswer $record,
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
     *     level_up: bool,
     *     badges_earned: Collection<int, Badge>,
     * }
     */
    public function __invoke(
        Student $student,
        DailyQuiz $quiz,
        Question $question,
        array $answer,
        int $timeTakenMs = 0,
    ): array {
        if (! $quiz->questions()->whereKey($question->id)->exists()) {
            throw new NotInDailyQuizException;
        }

        $question->loadMissing('options');
        $grader = $this->graders->for($question->type);

        try {
            $outcome = DB::transaction(function () use ($student, $quiz, $question, $grader, $answer, $timeTakenMs): array {
                $this->assertNotAnswered($student, $quiz, $question);

                $result = $grader->grade($question, $answer);
                $isScored = $result->isCorrect && $this->points->isScorable($student);

                // One try, not timed: the ordinary first-attempt value with no
                // speed bonus, then the daily multiplier on a right answer.
                $points = $this->points->points($question, $result->isCorrect, $isScored, 1, 0);

                if ($result->isCorrect && $isScored) {
                    $points *= (int) config('quiz.daily_quiz.points_multiplier');
                }

                // One try, so ordinary first-attempt XP. The daily multiplier is
                // for points, and nothing here counts as a "new" question.
                $xp = $this->xp->xp($result->isCorrect, 1);

                // Honest about history: the daily set may hand a child a question
                // they met in the feed, and first-attempt figures must say so.
                $attempt = QuestionResponse::query()
                    ->where('student_id', $student->id)
                    ->where('question_id', $question->id)
                    ->count() + 1;

                $timeTakenMs = max(0, min($timeTakenMs, 3_600_000));

                $response = $this->record->writeResponse(
                    $student, $question, $result->normalisedAnswer, $result->isCorrect,
                    $attempt, $isScored, $points, $xp, $timeTakenMs,
                );

                // The unique index is the real guard; this insert is where a
                // double-tap that slipped past assertNotAnswered() is stopped,
                // and the whole transaction - response, points and all - goes
                // with it.
                DailyQuizAnswer::query()->create([
                    'daily_quiz_id' => $quiz->id,
                    'student_id' => $student->id,
                    'question_id' => $question->id,
                    'question_response_id' => $response->id,
                    'is_correct' => $result->isCorrect,
                    'points_awarded' => $points,
                    'answered_at' => $response->answered_at,
                ]);

                $this->record->updateCounters($student, $result->isCorrect, $points, $xp, $timeTakenMs);

                // Question stats are NOT touched: they report how children do
                // on first sight of a question, and a daily answer is often not
                // that.

                ($this->updateProgress)($student, $question, $result->isCorrect);
                ($this->updateStreak)($student);
                ($this->rollupDailyStats)($response);

                return [
                    'response' => $response,
                    'level_up' => ($this->recalculateLevel)($student),
                    'badges_earned' => ($this->evaluateBadges)($student),
                ];
            });
        } catch (UniqueConstraintViolationException) {
            throw new DailyQuizAlreadyAnsweredException;
        }

        $this->record->announce($student, $outcome['level_up'], $outcome['badges_earned']);

        return [
            ...$outcome,
            'correct_answer' => $grader->correctAnswer($question),
        ];
    }

    private function assertNotAnswered(Student $student, DailyQuiz $quiz, Question $question): void
    {
        $answered = DailyQuizAnswer::query()
            ->where('daily_quiz_id', $quiz->id)
            ->where('student_id', $student->id)
            ->where('question_id', $question->id)
            ->exists();

        if ($answered) {
            throw new DailyQuizAlreadyAnsweredException;
        }
    }
}
