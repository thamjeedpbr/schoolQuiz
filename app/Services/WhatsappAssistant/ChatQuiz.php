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
 * Choice ids: `quiz` (a new set), `quiz:answer:<question>:<option>`.
 */
final class ChatQuiz
{
    public const START = 'quiz';

    public function __construct(
        private readonly QuikpairWhatsappService $send,
        private readonly QuizQuestions $questions,
    ) {}

    public static function owns(?string $choice): bool
    {
        return $choice === self::START || str_starts_with((string) $choice, self::START.':');
    }

    public function handle(WhatsappChat $chat, User $user, Student $student, string $choice): void
    {
        $parts = explode(':', $choice);

        if (($parts[1] ?? null) === 'answer') {
            $this->answer($chat, $user, $student, (int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0));

            return;
        }

        if (QuizQuestions::freeLeft($student) === 0) {
            app(WhatsappAssistant::class)->outOfFree($chat->wa_id, $user, student: $student);

            return;
        }

        $this->remember($chat, ['current' => null, 'at' => 0, 'right' => 0, 'points' => 0]);
        $this->ask($chat, $user, $student);
    }

    private function answer(WhatsappChat $chat, User $user, Student $student, int $questionId, int $optionId): void
    {
        $quiz = (array) ($chat->state['quiz'] ?? []);

        // Not the question that is out: an old message, or a second tap.
        if ((int) ($quiz['current'] ?? 0) !== $questionId || $questionId === 0) {
            return;
        }

        $question = Question::query()->with('options')->find($questionId);

        try {
            $result = $question === null ? null : $this->questions->answer($student, $question, $optionId);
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

        QuizQuestions::spendFree($student);

        $quiz = [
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
        $size = QuizQuestions::setSize();
        $freeLeft = QuizQuestions::freeLeft($student);

        $question = $at < $size && $freeLeft !== 0 ? $this->questions->next($student) : null;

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
        $freeLeft = QuizQuestions::freeLeft($student);

        // Today's free questions just ran out: the summary, and the way to more.
        if (! $empty && $freeLeft === 0) {
            app(WhatsappAssistant::class)->outOfFree(
                $chat->wa_id,
                $user,
                AssistantMessages::quizSummary((int) ($quiz['right'] ?? 0), (int) ($quiz['at'] ?? 0), (int) ($quiz['points'] ?? 0), 0),
                $student,
            );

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
            AssistantMessages::quizSummary((int) ($quiz['right'] ?? 0), (int) ($quiz['at'] ?? 0), (int) ($quiz['points'] ?? 0), $freeLeft),
            self::nextButtons($freeLeft),
        );
    }

    /**
     * After a set: another set, or Subscribe once today's free questions are gone.
     *
     * @return list<array{id: string, title: string}>
     */
    public static function nextButtons(?int $freeLeft): array
    {
        return [
            $freeLeft === 0
                ? ['id' => WhatsappAssistant::SUBSCRIBE, 'title' => '⭐ Subscribe']
                : ['id' => self::START, 'title' => '▶️ Next '.QuizQuestions::setSize()],
            ['id' => WhatsappAssistant::MENU, 'title' => 'Menu'],
        ];
    }

    /** @param  array<string, mixed>  $quiz */
    private function remember(WhatsappChat $chat, array $quiz): void
    {
        $chat->forceFill(['state' => [...($chat->state ?? []), 'quiz' => $quiz]])->save();
    }
}
