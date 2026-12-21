<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Actions\RecordAnswer;
use App\Actions\ServeQuestions;
use App\Enums\QuestionType;
use App\Exceptions\NoQuestionsAvailableException;
use App\Exceptions\QuestionAlreadyAnsweredException;
use App\Exceptions\ServeExpiredException;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Support\CurrentSubscription;
use App\Support\PeriodKey;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Questions in WhatsApp, in the chat or in a form - docs/whatsapp-assistant.md.
 *
 * A registered child is served by ServeQuestions and answers through
 * RecordAnswer, exactly as in the app: the same pool, retirement, decaying
 * points, lapsed allowance and leaderboards. Nothing here grades or scores. The
 * one addition is which questions WhatsApp can show (showable()) and the daily
 * free allowance for families who have not paid.
 *
 * The demo (no account) uses demoPool() and grade(): graded here, recorded
 * nowhere.
 */
final class QuizQuestions
{
    public function __construct(
        private readonly ServeQuestions $serve,
        private readonly RecordAnswer $record,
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
    public function nextSet(Student $student, int $limit): array
    {
        if ($limit < 1) {
            return [];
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
    public function next(Student $student): ?Question
    {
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
    public function answer(Student $student, Question $question, int $optionId): ?array
    {
        $question->loadMissing('options');

        if (! $question->options->contains('id', $optionId)) {
            return null;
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

    /** Free questions left today for this account, or null when unlimited. */
    public static function freeLeft(User $user): ?int
    {
        if (self::paid(CurrentSubscription::forAccount($user))) {
            return null;
        }

        return max(0, self::freeLimit() - RateLimiter::attempts(self::freeKey($user)));
    }

    /** Count one free question against today. */
    public static function spendFree(User $user): void
    {
        if (self::freeLeft($user) !== null) {
            RateLimiter::hit(self::freeKey($user), 86400);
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
    private static function freeKey(User $user): string
    {
        return 'wa-assistant:free:'.$user->id.':'.PeriodKey::day();
    }
}
