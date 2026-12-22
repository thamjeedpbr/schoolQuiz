<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Actions\RecordAnswer;
use App\Actions\RecordDailyQuizAnswer;
use App\Actions\ResolveDailyQuiz;
use App\Actions\ServeQuestions;
use App\Enums\QuestionType;
use App\Exceptions\DailyQuizAlreadyAnsweredException;
use App\Exceptions\NoDailyQuizException;
use App\Exceptions\NoQuestionsAvailableException;
use App\Exceptions\NotInDailyQuizException;
use App\Exceptions\QuestionAlreadyAnsweredException;
use App\Exceptions\ServeExpiredException;
use App\Models\DailyQuiz;
use App\Models\DailyQuizAnswer;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Student;
use App\Models\Subscription;
use App\Support\CurrentSubscription;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Questions in WhatsApp, in the chat or in a form - docs/whatsapp-assistant.md.
 *
 * A registered child is served by ServeQuestions and answers through
 * RecordAnswer, exactly as in the app: the same pool, retirement, decaying
 * points, lapsed allowance and leaderboards. Nothing here grades or scores. The
 * one addition is which questions WhatsApp can show (showable()).
 *
 * The daily quiz is open to every child here, as in the app ($daily): served
 * from today's set (the ones WhatsApp can show), answered through
 * RecordDailyQuizAnswer, once each, and "free left" is what remains of it. A
 * child who has not paid - a trial, an expired plan or none - plays that and
 * nothing else in WhatsApp. See dailyOnly().
 *
 * The demo (no account) uses demoPool() and grade(): graded here, recorded
 * nowhere.
 */
final class QuizQuestions
{
    public function __construct(
        private readonly ServeQuestions $serve,
        private readonly RecordAnswer $record,
        private readonly RecordDailyQuizAnswer $recordDaily,
    ) {}

    /**
     * Only kinds WhatsApp can show: multiple choice or true/false, no picture,
     * two to ten options (a list's limit) with a right one.
     *
     * @return Closure(Builder<Question>): mixed
     */
    public static function showable(): Closure
    {
        return static fn (Builder $q) => $q
            ->whereIn('questions.type', [QuestionType::Mcq->value, QuestionType::TrueFalse->value])
            ->whereDoesntHave('media')
            ->has('options', '>=', 2)
            ->has('options', '<=', 10)
            ->whereHas('options', fn (Builder $o) => $o->where('is_correct', true));
    }

    /**
     * Anything the free demo may show, from any class and either medium - the
     * random mix the app offers: live and checked, general, free, unpinned.
     *
     * @return Builder<Question>
     */
    public static function demoPool(): Builder
    {
        return Question::query()
            ->servable()
            // No student yet, so the default category - a demo is a taste of
            // what most families sign up for.
            ->inExamCategory(null)
            ->where('questions.is_general', true)
            ->whereNull('questions.level_id')
            ->where('questions.is_premium', false)
            ->where(self::showable());
    }

    /**
     * A demo's questions, at random - never a question and its translation
     * twin in the same five.
     *
     * @return list<int>
     */
    public static function demoIds(): array
    {
        return self::demoPool()->inRandomOrder()->limit(self::setSize() * 4)
            ->get(['questions.id', 'questions.translation_group_id'])
            ->unique(fn (Question $q): string => $q->translation_group_id !== null ? 'g'.$q->translation_group_id : 'q'.$q->id)
            ->take(self::setSize())
            ->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * The child's next questions from the feed, up to $limit, served (and so
     * reserved) together - a whole set for the questions form.
     *
     * @return list<Question>
     */
    public function nextSet(Student $student, int $limit, bool $daily = false): array
    {
        if ($limit < 1) {
            return [];
        }

        if ($daily || self::dailyOnly($student)) {
            return array_slice(self::dailyLeft($student), 0, $limit);
        }

        // The feed hands out one at a time (quiz.feed.max_limit), each served
        // question reserved, so asking again gives the next one.
        $set = [];

        while (count($set) < $limit) {
            try {
                $question = ($this->serve)($student, null, 1, null, self::showable())->first();
            } catch (NoQuestionsAvailableException) {
                break;
            }

            // Nothing new: revision handing back one already in this set.
            if ($question === null || isset($set[$question->id])) {
                break;
            }

            $set[$question->id] = $question->load('options');
        }

        return array_values($set);
    }

    /** The child's next question from the feed, or null when there is none. */
    public function next(Student $student, bool $daily = false): ?Question
    {
        if ($daily || self::dailyOnly($student)) {
            return self::dailyLeft($student)[0] ?? null;
        }

        try {
            $question = ($this->serve)($student, null, 1, null, self::showable())->first();
        } catch (NoQuestionsAvailableException) {
            return null;
        }

        return $question?->load('options');
    }

    /**
     * Record a child's answer, as the app would.
     *
     * @return array{correct: bool, answer: string|null, explanation: string|null, points: int}|null
     *                                                                                                null when the tap no longer counts (answered already, or the serve ran out)
     *
     * @throws \App\Exceptions\SubscriptionRequiredException a lapsed family's daily allowance is spent
     */
    public function answer(Student $student, Question $question, int $optionId, bool $daily = false): ?array
    {
        $question->loadMissing('options');

        if (! $question->options->contains('id', $optionId)) {
            return null;
        }

        if ($daily || self::dailyOnly($student)) {
            return $this->answerDaily($student, $question, $optionId);
        }

        try {
            ['response' => $response] = ($this->record)($student, $question, ['option_id' => $optionId]);
        } catch (QuestionAlreadyAnsweredException|ServeExpiredException) {
            return null;
        }

        return [
            'correct' => (bool) $response->is_correct,
            'answer' => self::correctLine($question),
            'explanation' => $question->explanationForStudent(),
            'points' => (int) $response->points_awarded,
        ];
    }

    /**
     * A daily-quiz answer.
     *
     * @return array{correct: bool, answer: string|null, explanation: string|null, points: int}|null
     */
    private function answerDaily(Student $student, Question $question, int $optionId): ?array
    {
        $quiz = self::todaysQuiz($student);

        if ($quiz === null) {
            return null;
        }

        try {
            ['response' => $response] = ($this->recordDaily)($student, $quiz, $question, ['option_id' => $optionId]);
        } catch (DailyQuizAlreadyAnsweredException|NotInDailyQuizException) {
            return null;
        }

        return [
            'correct' => (bool) $response->is_correct,
            'answer' => self::correctLine($question),
            'explanation' => $question->explanationForStudent(),
            'points' => (int) $response->points_awarded,
        ];
    }

    /**
     * True for a child who plays only the daily quiz in WhatsApp: anyone who has
     * not paid, a trial included, while `free_questions_per_day` is 0 (the
     * default). Raising it gives them feed questions here again - a child with
     * no plan at all also needs `lapsed_daily_limit` above 0.
     */
    public static function dailyOnly(?Student $student): bool
    {
        if ($student === null || self::paid(CurrentSubscription::forStudent($student))) {
            return false;
        }

        return self::freeLimit() === 0 || CurrentSubscription::dailyLimitFor($student) === 0;
    }

    /**
     * Where this child is in today's daily quiz: `here` left to answer in
     * WhatsApp, `left` altogether (the rest need the app), and when the next one
     * opens. Null when there is no quiz for them today.
     *
     * @return array{here: int, left: int, next_at: CarbonImmutable}|null
     */
    public static function dailyStatus(Student $student): ?array
    {
        $quiz = self::todaysQuiz($student);

        if ($quiz === null) {
            return null;
        }

        $answered = $quiz->answers()->where('student_id', $student->id)->count();

        return [
            'here' => count(self::dailyLeft($student)),
            'left' => max(0, $quiz->questions()->count() - $answered),
            'next_at' => $quiz->nextOpensAt(),
        ];
    }

    /**
     * Today's daily-quiz questions this child has not answered yet, in the
     * set's order - only those WhatsApp can show. The rest (pictures, typed
     * answers) are left for the app.
     *
     * @return list<Question>
     */
    public static function dailyLeft(Student $student): array
    {
        $quiz = self::todaysQuiz($student);

        if ($quiz === null) {
            return [];
        }

        $answered = DailyQuizAnswer::query()
            ->where('daily_quiz_id', $quiz->id)
            ->where('student_id', $student->id)
            ->pluck('question_id');

        return $quiz->questions()
            ->where(self::showable())
            ->whereNotIn('questions.id', $answered)
            ->with('options')
            ->get()
            ->all();
    }

    /** Today's set for this child, or null - no class, or nothing to build it from. */
    private static function todaysQuiz(Student $student): ?DailyQuiz
    {
        try {
            return app(ResolveDailyQuiz::class)($student);
        } catch (NoDailyQuizException) {
            return null;
        }
    }

    /**
     * Grade without recording - the demo's answers.
     *
     * @return array{correct: bool, answer: string|null, explanation: string|null, points: int}|null
     */
    public static function grade(Question $question, int $optionId): ?array
    {
        $chosen = $question->loadMissing('options')->options->firstWhere('id', $optionId);

        if (! $chosen instanceof QuestionOption) {
            return null;
        }

        return [
            'correct' => (bool) $chosen->is_correct,
            'answer' => self::correctLine($question),
            'explanation' => $question->explanationForStudent(),
            'points' => 0,
        ];
    }

    /** "B) Kozhikode" - the right option with its letter. */
    public static function correctLine(Question $question): ?string
    {
        $correct = $question->options->firstWhere('is_correct', true);

        return $correct instanceof QuestionOption ? self::letter($question, $correct).') '.$correct->body : null;
    }

    /**
     * A question for the chat: "*A)* option" lines for the message, and list
     * rows whose ids are `<prefix>:<question>:<option>`.
     *
     * @return array{lines: list<string>, rows: list<array{id: string, title: string, description?: string}>}
     */
    public static function forChat(Question $question, string $prefix): array
    {
        $lines = [];
        $rows = [];

        foreach ($question->loadMissing('options')->options as $option) {
            $letter = self::letter($question, $option);
            $lines[] = "*{$letter})* {$option->body}";
            $title = "{$letter}) {$option->body}";
            $row = [
                'id' => "{$prefix}:{$question->id}:{$option->id}",
                'title' => AssistantMessages::limit($title, 24),
            ];

            // Too long for a row's title (24): the whole option underneath, in
            // the description (72) - and in the question text above, always.
            if (mb_strlen($title) > 24) {
                $row['description'] = AssistantMessages::limit((string) $option->body, 72);
            }

            $rows[] = $row;
        }

        return ['lines' => $lines, 'rows' => $rows];
    }

    public static function letter(Question $question, QuestionOption $option): string
    {
        $index = $question->options->search(fn (QuestionOption $o): bool => $o->id === $option->id);

        return chr(ord('A') + (int) $index);
    }

    /** Paid, and not on a trial: answers here are not counted. */
    public static function paid(?Subscription $subscription): bool
    {
        return $subscription !== null && $subscription->isEntitled() && ! $subscription->isTrialing();
    }

    /**
     * Questions left today for this child, or null when unlimited. In the daily
     * quiz - the only thing an unpaid child plays here - what is left of today's
     * set. Each child has their own: plans, and so allowances, belong to the
     * student.
     */
    public static function freeLeft(?Student $student, bool $daily = false): ?int
    {
        if ($student === null) {
            return 0;
        }

        if ($daily || self::dailyOnly($student)) {
            return count(self::dailyLeft($student));
        }

        if (self::paid(CurrentSubscription::forStudent($student))) {
            return null;
        }

        return max(0, self::freeLimit() - RateLimiter::attempts(self::freeKey($student)));
    }

    /** Count one free question against today. */
    public static function spendFree(Student $student, bool $daily = false): void
    {
        // The daily quiz counts itself: each question is answerable once.
        if ($daily || self::dailyOnly($student)) {
            return;
        }

        if (self::freeLeft($student) !== null) {
            RateLimiter::hit(self::freeKey($student), 86400);
        }
    }

    public static function freeLimit(): int
    {
        return max(0, (int) config('quiz.whatsapp_assistant.free_questions_per_day'));
    }

    /** One to eight: the questions form has a screen per question. */
    public static function setSize(): int
    {
        return min(8, max(1, (int) config('quiz.whatsapp_assistant.set_size')));
    }

    /** Keyed by India's day, so it turns over at midnight IST. */
    private static function freeKey(Student $student): string
    {
        return 'wa-assistant:free:student:'.$student->id.':'.PeriodKey::day();
    }
}
