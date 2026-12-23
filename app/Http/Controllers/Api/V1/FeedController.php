<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAnswer;
use App\Actions\AssertAnswerAllowance;
use App\Actions\ServeQuestions;
use App\Enums\Difficulty;
use App\Enums\Feature;
use App\Enums\QuestionStateStatus;
use App\Enums\QuestionType;
use App\Http\Requests\AnswerRequest;
use App\Http\Resources\AnsweredQuestionResource;
use App\Http\Resources\ExamCategoryResource;
use App\Http\Resources\FeedQuestionResource;
use App\Http\Resources\SubjectResource;
use App\Models\Question;
use App\Models\UserQuestionState;
use App\Models\UserSubjectProgress;
use App\Support\CurrentStudent;
use App\Support\CurrentSubscription;
use App\Support\TimedQuizFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The loop that is the product: one question, one answer, the next question.
 *
 * There is no quiz, level or paper. A student in class N is served questions from
 * every class up to N, in their own medium, from their current difficulty band. A
 * question answered correctly is never served to that student again; one answered
 * wrongly comes back later until it is right.
 *
 * `GET /feed/next` never contains the answer - not by convention, but because
 * FeedQuestionResource has no field to put it in.
 *
 * @group The feed
 */
final class FeedController extends BaseController
{
    /**
     * The next question. One at a time - the student answers, sees the result, then
     * calls this again. Never contains answers or explanations -
     * FeedQuestionResource has no such fields.
     */
    public function next(Request $request, ServeQuestions $serve, AssertAnswerAllowance $allowance): JsonResponse
    {
        // Resolved once: it is a query, and the level rule below needs it too.
        $student = CurrentStudent::from($request);

        // `type` narrows the pool to one kind of question, so "Fill in the blanks"
        // serves fill-in-the-blanks and nothing else. Validated against the enum
        // rather than passed through: an unknown value must be a 422, not a
        // silently empty feed that reads as "you have finished the bank".
        $timed = $request->input('mode') === 'timed';

        $validated = $request->validate([
            // A timed run may only name a subject the panel lists for it.
            'subject_id' => [
                'nullable', 'integer',
                ...($timed ? [Rule::exists('subjects', 'id')->where('in_timed_quiz', true)] : []),
            ],
            'limit' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', Rule::enum(QuestionType::class)],
            // Timed runs are counted in the browser, but the server has to know
            // about them to lock them separately from the plain random feed.
            'mode' => ['nullable', Rule::in(['random', 'timed'])],
            // Timed Quiz only - see timedOptions() for what may be sent.
            'exam_category_id' => [
                'nullable', 'integer', 'prohibited_unless:mode,timed',
                Rule::exists('exam_categories', 'id')->where('is_active', true)->where('in_timed_quiz', true),
            ],
            'difficulty' => ['nullable', 'prohibited_unless:mode,timed', Rule::enum(Difficulty::class)],
            // Replaying a level already reached, from the journey map. Temporary:
            // nothing is stored, so leaving the replay is just not sending it.
            'level' => [
                'nullable', 'integer', 'min:1',
                'max:'.$student->level,
                'prohibits:fix_it,new,subject_id,type',
            ],
            // The Fix-it Box: missed and wrong questions from every level.
            'fix_it' => ['nullable', 'boolean', 'prohibits:new,subject_id,type'],
            // Only questions added recently that this student has not answered.
            'new' => ['nullable', 'boolean', 'prohibits:subject_id,type'],
        ]);

        foreach (self::featuresFor($validated) as $feature) {
            CurrentSubscription::assert($student, $feature);
        }

        // A lapsed family whose allowance is spent (with the default of 0, every
        // lapsed family: they get the daily quiz and nothing else) is told so
        // here, before a question is shown, rather than after answering it.
        $allowance($student);

        $limit = isset($validated['limit']) ? (int) $validated['limit'] : null;

        if (isset($validated['level'])) {
            return $this->ok(FeedQuestionResource::collection($serve->replay($student, (int) $validated['level'], $limit)));
        }

        if ($request->boolean('fix_it')) {
            return $this->ok(FeedQuestionResource::collection($serve->fixIt($student, $limit)));
        }

        if ($request->boolean('new')) {
            return $this->ok(FeedQuestionResource::collection($serve->newOnly($student, $limit)));
        }

        $questions = $serve(
            $student,
            isset($validated['subject_id']) ? (int) $validated['subject_id'] : null,
            $limit,
            isset($validated['type']) ? QuestionType::from((string) $validated['type']) : null,
            $timed ? TimedQuizFilters::narrow(
                isset($validated['exam_category_id']) ? (int) $validated['exam_category_id'] : null,
                isset($validated['difficulty']) ? Difficulty::from((string) $validated['difficulty']) : null,
            ) : null,
        );

        return $this->ok(FeedQuestionResource::collection($questions));
    }

    /**
     * What this student can choose from before starting a Timed Quiz.
     *
     * Subjects and exam categories are the ones an administrator has ticked
     * "Show in Timed Quiz"; difficulties are those the bank has. Send the
     * choices back to `GET /feed/next?mode=timed` as `subject_id`,
     * `exam_category_id` and `difficulty`. All are optional.
     *
     * `types` is always empty: a Timed Quiz mixes every question type at random.
     * The key stays because released apps read it, and an empty list is what
     * makes them hide their type picker.
     */
    public function timedOptions(Request $request): JsonResponse
    {
        $student = CurrentStudent::from($request);

        CurrentSubscription::assert($student, Feature::TimedQuiz);

        $options = TimedQuizFilters::optionsFor($student);

        return $this->ok([
            'subjects' => SubjectResource::collection($options['subjects']),
            'exam_categories' => ExamCategoryResource::collection($options['exam_categories']),
            'types' => [],
            'difficulties' => array_map(
                static fn (Difficulty $difficulty): array => ['value' => $difficulty->value, 'label' => $difficulty->label()],
                $options['difficulties'],
            ),
        ]);
    }

    /**
     * Which plan features a feed request uses. All of them must be included.
     *
     * Every filter is its own feature, so adding `subject_id` to a photo quiz
     * cannot reach subject practice on a plan without it. A request with no
     * filter at all is the Random Quiz.
     *
     * @param  array<string, mixed>  $validated
     * @return list<Feature>
     */
    private static function featuresFor(array $validated): array
    {
        // A replay and the new questions are part of the journey map, and the
        // Fix-it Box part of revision - each is its own feature, never the
        // Random Quiz.
        if (isset($validated['level']) || ! empty($validated['new'])) {
            return [Feature::Journey];
        }

        if (! empty($validated['fix_it'])) {
            return [Feature::Review];
        }

        $features = [];

        if (($validated['mode'] ?? null) === 'timed') {
            $features[] = Feature::TimedQuiz;
        }

        if (isset($validated['type'])) {
            $features[] = $validated['type'] === QuestionType::ImageIdentify->value
                ? Feature::PhotoQuiz
                : Feature::TypeQuiz;
        }

        if (isset($validated['subject_id'])) {
            $features[] = Feature::SubjectPractice;
        }

        return $features === [] ? [Feature::RandomQuiz] : $features;
    }

    /**
     * Records one answer permanently and returns the verdict, the correct answer
     * and the explanation - the only response that carries them.
     */
    public function answer(AnswerRequest $request, RecordAnswer $record): JsonResponse
    {
        $student = CurrentStudent::from($request);
        $question = Question::query()->findOrFail($request->integer('question_id'));

        [
            'response' => $response,
            'correct_answer' => $correctAnswer,
            'level_up' => $levelUp,
            'badges_earned' => $badgesEarned,
        ] = $outcome = $record(
            $student,
            $question,
            $request->array('answer'),
            $request->integer('time_taken_ms'),
        );

        $streak = UserSubjectProgress::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $question->subject_id)
            ->value('streak_correct') ?? 0;

        $nextReviewAt = UserQuestionState::query()
            ->where('student_id', $student->id)
            ->where('question_id', $question->id)
            ->value('next_review_at');

        return $this->ok(
            new AnsweredQuestionResource(
                $response,
                $correctAnswer,
                $question->explanationForStudent(),
                $nextReviewAt?->toIso8601String(),
                (int) $streak,
                $levelUp,
                $badgesEarned,
                $outcome['is_revision'],
            ),
            $response->is_correct ? 'Correct!' : 'Not quite - try again later.',
        );
    }

    /**
     * How full the Fix-it Box is: questions from passed levels never answered,
     * and questions answered wrongly at any level. Draws the floating button.
     */
    public function fixIt(Request $request, ServeQuestions $serve): JsonResponse
    {
        return $this->ok($serve->fixItCounts(CurrentStudent::from($request)));
    }

    /** How many previously wrong questions are waiting to come back. */
    public function review(Request $request): JsonResponse
    {
        $student = CurrentStudent::from($request);

        $due = UserQuestionState::query()
            ->where('student_id', $student->id)
            ->where('status', QuestionStateStatus::Wrong)
            ->whereNotNull('next_review_at');

        return $this->ok([
            'due_now' => (clone $due)->where('next_review_at', '<=', now())->count(),
            'pending' => (clone $due)->where('next_review_at', '>', now())->count(),
            'next_review_at' => (clone $due)->orderBy('next_review_at')
                ->value('next_review_at')?->toIso8601String(),
        ]);
    }
}
