<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Models\Question;
use App\Models\WhatsappChat;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use App\Support\PeriodKey;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Five free questions for a number with no account - docs/whatsapp-assistant.md.
 *
 * Nothing is recorded: there is no student to record it against. Where the
 * family is - the five questions, which one is
 * out and how many were right - lives in `whatsapp_chats.state['demo']`, and the
 * answer key never leaves the server: a tap carries the option id, and it is
 * graded here.
 *
 * Choice ids: `demo` (start: five random questions at once),
 * `demo:answer:<question>:<option>`.
 */
final class Demo
{
    public const START = 'demo';

    public function __construct(private readonly QuikpairWhatsappService $send) {}

    /** Whether this choice belongs to the demo. */
    public static function owns(?string $choice): bool
    {
        return $choice === self::START || str_starts_with((string) $choice, self::START.':');
    }

    public function handle(WhatsappChat $chat, string $choice): void
    {
        $parts = explode(':', $choice);

        // Anything else - "demo", or a class/medium row from an older message -
        // starts five random questions at once.
        ($parts[1] ?? null) === 'answer'
            ? $this->answer($chat, (int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0))
            : $this->begin($chat);
    }

    /** Whether this number may still try the demo today (`demos_per_day`, one set of five by default). */
    public static function left(WhatsappChat $chat): bool
    {
        return ! RateLimiter::tooManyAttempts(self::key($chat->phone), self::perDay());
    }

    /**
     * After a demo: Register - and another try only while today has one left.
     *
     * @return list<array{id: string, title: string}>
     */
    public static function afterDemo(string $phone): array
    {
        return [
            ['id' => WhatsappAssistant::REGISTER, 'title' => '✍️ Register'],
            ...(RateLimiter::tooManyAttempts(self::key($phone), self::perDay()) ? [] : [['id' => self::START, 'title' => '🔁 Try again']]),
        ];
    }

    private static function key(string $phone): string
    {
        return 'wa-assistant:demos:'.$phone.':'.PeriodKey::day();
    }

    private static function perDay(): int
    {
        return max(1, (int) config('quiz.whatsapp_assistant.demos_per_day'));
    }

    /**
     * Count one demo against this number's day, or say there are none left.
     * Shared with the questions form, which starts demos too.
     */
    public static function spend(QuikpairWhatsappService $send, WhatsappChat $chat): bool
    {
        $key = self::key($chat->phone);

        if (! self::left($chat)) {
            $send->sendButtons($chat->wa_id, AssistantMessages::demoLimit(), [
                ['id' => WhatsappAssistant::REGISTER, 'title' => '✍️ Register'],
            ]);

            return false;
        }

        RateLimiter::hit($key, 86400);

        return true;
    }

    private function begin(WhatsappChat $chat): void
    {
        if (! self::spend($this->send, $chat)) {
            return;
        }

        $ids = QuizQuestions::demoIds();

        if ($ids === []) {
            $this->send->sendButtons($chat->wa_id, AssistantMessages::demoEmpty(), [
                ['id' => WhatsappAssistant::REGISTER, 'title' => '✍️ Register'],
            ]);

            return;
        }

        $this->remember($chat, ['ids' => $ids, 'at' => 0, 'right' => 0]);
        $this->ask($chat);
    }

    private function answer(WhatsappChat $chat, int $questionId, int $optionId): void
    {
        $demo = (array) ($chat->state['demo'] ?? []);
        $ids = array_map('intval', (array) ($demo['ids'] ?? []));
        $at = (int) ($demo['at'] ?? 0);

        // An old question's row, a finished demo, or a made-up id: the tap counts
        // for nothing - tapping twice must not score twice.
        if (($ids[$at] ?? null) !== $questionId) {
            return;
        }

        $question = Question::query()->with('options')->find($questionId);
        $result = $question === null ? null : QuizQuestions::grade($question, $optionId);

        if ($result === null) {
            return;
        }

        $right = (int) ($demo['right'] ?? 0) + ($result['correct'] ? 1 : 0);

        $this->remember($chat, [...$demo, 'at' => $at + 1, 'right' => $right]);

        $this->send->sendText($chat->wa_id, AssistantMessages::demoResult($result['correct'], $result['answer'], $result['explanation']));

        if ($at + 1 < count($ids)) {
            $this->ask($chat->refresh());

            return;
        }

        $this->send->sendButtons($chat->wa_id, AssistantMessages::demoSummary($right, count($ids)), self::afterDemo($chat->phone));
    }

    /** The question that is out now, as text plus a list of its options to tap. */
    private function ask(WhatsappChat $chat): void
    {
        $demo = (array) ($chat->state['demo'] ?? []);
        $ids = (array) ($demo['ids'] ?? []);
        $at = (int) ($demo['at'] ?? 0);
        $question = Question::query()->with('options')->find($ids[$at] ?? 0);

        if ($question === null) {
            return;
        }

        ['lines' => $lines, 'rows' => $rows] = QuizQuestions::forChat($question, 'demo:answer');

        $this->send->sendList(
            $chat->wa_id,
            AssistantMessages::demoQuestion($at + 1, count($ids), (string) $question->body, $lines),
            [['title' => 'Your answer', 'rows' => $rows]],
            ['button' => 'Answer'],
        );
    }

    /** @param  array<string, mixed>  $demo */
    private function remember(WhatsappChat $chat, array $demo): void
    {
        $chat->forceFill(['state' => [...($chat->state ?? []), 'demo' => $demo]])->save();
    }
}
