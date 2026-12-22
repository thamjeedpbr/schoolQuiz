<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Exceptions\SubscriptionRequiredException;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;

/**
 * A registered child's questions in the chat, a set at a time -
 * docs/whatsapp-assistant.md.
 *
 * Served and recorded by the app's own actions (QuizQuestions), so this is the
 * feed in another window, not a quiz: the "set" is pacing for a chat, and
 * nothing about it is stored beyond where the child is in it
 * (`whatsapp_chats.state['quiz']`).
 *
 * Choice ids: `quiz` (a new set), `daily` (today's daily quiz),
 * `quiz:answer:<question>:<option>`. Which of the two is being played is in the
 * state, not in the answer's id, so a tap cannot choose how it is scored.
 */
final class ChatQuiz
{
    public const START = 'quiz';

    /** Today's daily quiz - open to every child, paid or not. */
    public const DAILY = 'daily';

    public function __construct(
        private readonly QuikpairWhatsappService $send,
        private readonly QuizQuestions $questions,
    ) {}

    public static function owns(?string $choice): bool
    {
        return $choice === self::START || $choice === self::DAILY || str_starts_with((string) $choice, self::START.':');
    }

    public function handle(WhatsappChat $chat, User $user, Student $student, string $choice): void
    {
        $parts = explode(':', $choice);

        if (($parts[1] ?? null) === 'answer') {
            $this->answer($chat, $user, $student, (int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0));

            return;
        }

        $daily = self::isDaily($choice, $student);

        if (QuizQuestions::freeLeft($student, $daily) === 0) {
            app(WhatsappAssistant::class)->nothingLeft($chat->wa_id, $user, $student, $daily);

            return;
        }

        $this->remember($chat, ['daily' => $daily, 'current' => null, 'at' => 0, 'right' => 0, 'points' => 0]);
        $this->ask($chat, $user, $student);
    }

    /** Whether a tap starts the daily quiz: asked for, or all this child may play here. */
    public static function isDaily(string $choice, Student $student): bool
    {
        return $choice === self::DAILY || QuizQuestions::dailyOnly($student);
    }

    private function answer(WhatsappChat $chat, User $user, Student $student, int $questionId, int $optionId): void
    {
        $quiz = (array) ($chat->state['quiz'] ?? []);

        // Not the question that is out: an old message, or a second tap.
        if ((int) ($quiz['current'] ?? 0) !== $questionId || $questionId === 0) {
            return;
        }

        $daily = (bool) ($quiz['daily'] ?? false);
        $question = Question::query()->with('options')->find($questionId);

        try {
            $result = $question === null ? null : $this->questions->answer($student, $question, $optionId, $daily);
        } catch (SubscriptionRequiredException) {
            // The family's daily allowance across the app ran out mid-set.
            $this->remember($chat, [...$quiz, 'current' => null]);
            app(WhatsappAssistant::class)->outOfFree($chat->wa_id, $user, student: $student);

            return;
        }

        if ($result === null) {
            // Answered already somewhere else, or the serve ran out: move on.
            $this->remember($chat, [...$quiz, 'current' => null]);
            $this->ask($chat->refresh(), $user, $student);

            return;
        }

        QuizQuestions::spendFree($student, $daily);

        $quiz = [
            'daily' => $daily,
            'current' => null,
            'at' => (int) ($quiz['at'] ?? 0) + 1,
            'right' => (int) ($quiz['right'] ?? 0) + ($result['correct'] ? 1 : 0),
            'points' => (int) ($quiz['points'] ?? 0) + $result['points'],
        ];
        $this->remember($chat, $quiz);

        $this->send->sendText($chat->wa_id, AssistantMessages::demoResult($result['correct'], $result['answer'], $result['explanation'], $result['points']));

        $this->ask($chat->refresh(), $user, $student);
    }

    /** The next question - or, the set done, the free allowance spent or the bank empty, the summary. */
    private function ask(WhatsappChat $chat, User $user, Student $student): void
    {
        $quiz = (array) ($chat->state['quiz'] ?? []);
        $at = (int) ($quiz['at'] ?? 0);
        $daily = (bool) ($quiz['daily'] ?? false);
        $size = QuizQuestions::setSize();
        $freeLeft = QuizQuestions::freeLeft($student, $daily);

        $question = $at < $size && $freeLeft !== 0 ? $this->questions->next($student, $daily) : null;

        if ($question === null) {
            $this->finish($chat, $user, $student, $at === 0 && $freeLeft !== 0);

            return;
        }

        $this->remember($chat, [...$quiz, 'current' => $question->id]);

        ['lines' => $lines, 'rows' => $rows] = QuizQuestions::forChat($question, 'quiz:answer');
        $of = $freeLeft === null ? $size : min($size, $at + $freeLeft);

        $this->send->sendList(
            $chat->wa_id,
            AssistantMessages::demoQuestion($at + 1, $of, (string) $question->body, $lines),
            [['title' => 'Your answer', 'rows' => $rows]],
            ['button' => 'Answer'],
        );
    }

    private function finish(WhatsappChat $chat, User $user, Student $student, bool $empty): void
    {
        $quiz = (array) ($chat->state['quiz'] ?? []);
        $daily = (bool) ($quiz['daily'] ?? false);
        $freeLeft = QuizQuestions::freeLeft($student, $daily);
        $at = (int) ($quiz['at'] ?? 0);
        $score = AssistantMessages::quizScore((int) ($quiz['right'] ?? 0), $at, (int) ($quiz['points'] ?? 0));

        // Today's free questions, or the daily quiz, just ran out: the score,
        // and what comes next.
        if (! $empty && $freeLeft === 0) {
            app(WhatsappAssistant::class)->nothingLeft($chat->wa_id, $user, $student, $daily, $at > 0 ? $score : null);

            return;
        }

        if ($empty) {
            $this->send->sendButtons($chat->wa_id, AssistantMessages::quizNone(), [
                ['id' => WhatsappAssistant::MENU, 'title' => 'Menu'],
            ]);

            return;
        }

        $this->send->sendButtons(
            $chat->wa_id,
            AssistantMessages::quizSummary($score, $freeLeft, $daily),
            self::nextButtons($freeLeft, $daily),
        );
    }

    /**
     * After a set: another set, or Subscribe once today's free questions are gone.
     *
     * @return list<array{id: string, title: string}>
     */
    public static function nextButtons(?int $freeLeft, bool $daily = false): array
    {
        return [
            $freeLeft === 0
                ? ['id' => WhatsappAssistant::SUBSCRIBE, 'title' => '⭐ Subscribe']
                : ['id' => $daily ? self::DAILY : self::START, 'title' => '▶️ Next '.min(QuizQuestions::setSize(), $freeLeft ?? PHP_INT_MAX)],
            ['id' => WhatsappAssistant::MENU, 'title' => 'Menu'],
        ];
    }

    /** @param  array<string, mixed>  $quiz */
    private function remember(WhatsappChat $chat, array $quiz): void
    {
        $chat->forceFill(['state' => [...($chat->state ?? []), 'quiz' => $quiz]])->save();
    }
}
