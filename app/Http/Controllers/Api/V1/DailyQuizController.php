<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordDailyQuizAnswer;
use App\Actions\ResolveDailyQuiz;
use App\Http\Requests\AnswerRequest;
use App\Http\Resources\AnsweredQuestionResource;
use App\Http\Resources\DailyQuizResource;
use App\Models\DailyQuiz;
use App\Models\DailyQuizAnswer;
use App\Models\Question;
use App\Models\Student;
use App\Models\UserSubjectProgress;
use App\Support\CurrentStudent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The daily quiz: one fixed set a day, the same for every child in a class,
 * each question answered once, right answers worth double.
 *
 * The one exception to "there are no quizzes" - see docs/daily-quiz.md.
 *
 * @group Daily quiz
 */
final class DailyQuizController extends BaseController
{
    /**
     * Today's quiz for this student: progress so far, and the questions still to
     * answer in order. Opening it builds the day's set for the class if nobody
     * has yet. `questions` is empty once everything is answered.
     */
    public function show(Request $request, ResolveDailyQuiz $resolve): JsonResponse
    {
        $student = CurrentStudent::from($request);
        $quiz = $resolve($student);
        $answers = $this->answersFor($student, $quiz);

        $remaining = $quiz->questions()
            ->with('options')
            ->whereNotIn('questions.id', $answers->pluck('question_id'))
            ->get();

        return $this->ok(new DailyQuizResource($quiz, $quiz->questions()->count(), $answers, $remaining));
    }

    /**
     * Answers one question of today's quiz. The verdict has the same shape as
     * `POST /answers`; `daily_quiz` is the progress after this answer.
     */
    public function answer(AnswerRequest $request, ResolveDailyQuiz $resolve, RecordDailyQuizAnswer $record): JsonResponse
    {
        $student = CurrentStudent::from($request);
        $quiz = $resolve($student);
        $question = Question::query()->findOrFail($request->integer('question_id'));

        [
            'response' => $response,
            'correct_answer' => $correctAnswer,
            'level_up' => $levelUp,
            'badges_earned' => $badgesEarned,
        ] = $record($student, $quiz, $question, $request->array('answer'), $request->integer('time_taken_ms'));

        $streak = UserSubjectProgress::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $question->subject_id)
            ->value('streak_correct') ?? 0;

        return $this->ok(
            [
                // A daily answer never schedules a review, so no next_review_at.
                'answer' => new AnsweredQuestionResource(
                    $response,
                    $correctAnswer,
                    $question->explanationForStudent(),
                    null,
                    (int) $streak,
                    $levelUp,
                    $badgesEarned,
                ),
                'daily_quiz' => new DailyQuizResource(
                    $quiz,
                    $quiz->questions()->count(),
                    $this->answersFor($student, $quiz),
                ),
            ],
            $response->is_correct ? 'Correct!' : 'Not quite.',
        );
    }

    /** @return Collection<int, DailyQuizAnswer> */
    private function answersFor(Student $student, DailyQuiz $quiz): Collection
    {
        return DailyQuizAnswer::query()
            ->where('daily_quiz_id', $quiz->id)
            ->where('student_id', $student->id)
            ->get(['question_id', 'is_correct', 'points_awarded']);
    }
}
