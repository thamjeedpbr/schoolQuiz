<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Enums\Medium;
use App\Exceptions\SubscriptionRequiredException;
use App\Models\Grade;
use App\Models\QuikpairConnection;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Models\WhatsappFlowSession;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use App\Support\AfterResponse;
use Illuminate\Support\Str;

/**
 * Questions as a WhatsApp Flow (form) - docs/whatsapp-assistant.md.
 *
 * One form, two uses, told apart by the session our flow_token points at:
 *
 *  - `quiz`: a registered child's next set. Every question comes from
 *    ServeQuestions and every answer goes through RecordAnswer (QuizQuestions),
 *    exactly as in the chat and the app.
 *  - `demo`: a number with no account picks a class and medium on START and
 *    answers a set that is graded here and recorded nowhere.
 *
 * The form shows one question per screen (Q1…Qn) with the last answer's result
 * at the top, and a SUMMARY. A set may end early - free questions used up, or
 * nothing left to serve - so every question screen may also go to SUMMARY.
 */
final class QuizForm
{
    public const QUIZ = 'quiz';

    public const DEMO = 'demo';

    public function __construct(private readonly QuizQuestions $questions) {}

    /** A registered child's next set, as a form. */
    public function send(QuikpairWhatsappService $send, WhatsappChat $chat, User $user, Student $student): void
    {
        $this->open($send, $chat, self::QUIZ, AssistantMessages::quizForm(), 'Start', $user, ['student_id' => $student->id]);
    }

    /** The free demo, as a form. */
    public function sendDemo(QuikpairWhatsappService $send, WhatsappChat $chat): void
    {
        $this->open($send, $chat, self::DEMO, AssistantMessages::demoForm(), 'Try questions');
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function open(QuikpairWhatsappService $send, WhatsappChat $chat, string $purpose, string $body, string $cta, ?User $user = null, array $answers = []): void
    {
        $connection = QuikpairConnection::current();
        $token = 'sq_'.Str::random(40);

        WhatsappFlowSession::query()->create([
            'token_hash' => hash('sha256', $token),
            'purpose' => $purpose,
            'phone' => $chat->phone,
            'wa_id' => $chat->wa_id,
            'user_id' => $user?->id,
            'answers' => [...$answers, 'at' => 0, 'right' => 0, 'points' => 0],
            'expires_at' => now()->addHours(max(1, (int) config('quiz.whatsapp_assistant.form_hours'))),
        ]);

        $send->sendFlow($chat->wa_id, $body, (string) $connection?->quiz_meta_flow_id, $token, $cta);
    }

    /**
     * One forwarded request: INIT, BACK or data_exchange.
     *
     * @param  array<string, mixed>  $request
     * @return array{screen: string, data: array<string, mixed>}
     */
    public function respond(array $request): array
    {
        $token = (string) ($request['flow_token'] ?? '');
        $session = WhatsappFlowSession::open($token, self::QUIZ) ?? WhatsappFlowSession::open($token, self::DEMO);

        if ($session === null) {
            return $this->summary(AssistantMessages::formExpired(), '', '');
        }

        $state = (array) $session->answers;
        $action = strtolower((string) ($request['action'] ?? ''));
        $screen = (string) ($request['screen'] ?? '');

        if ($action === 'data_exchange' && $screen === 'START' && $session->purpose === self::DEMO) {
            return $this->begin($session, (array) ($request['data'] ?? []));
        }

        if ($action === 'data_exchange' && str_starts_with($screen, 'Q')) {
            return $this->answer($session, $state, (int) (((array) ($request['data'] ?? []))['answer'] ?? 0));
        }

        // INIT, or BACK: where the set is now.
        if ($session->purpose === self::DEMO && ! isset($state['ids'])) {
            return $this->start();
        }

        return $this->ask($session, $state, '');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function begin(WhatsappFlowSession $session, array $data): array
    {
        $grade = Grade::query()->whereKey((int) ($data['grade_id'] ?? 0))->where('is_active', true)->first();
        $medium = Medium::tryFrom((string) ($data['medium'] ?? ''));

        if ($grade === null || $medium === null) {
            return $this->start('Choose a class and a medium.');
        }

        $ids = QuizQuestions::demoPool($grade, $medium)->inRandomOrder()->limit(QuizQuestions::setSize())->pluck('questions.id')->all();

        if ($ids === []) {
            return $this->start(AssistantMessages::demoEmpty());
        }

        $state = ['ids' => $ids, 'at' => 0, 'right' => 0, 'points' => 0];
        $session->forceFill(['answers' => $state])->save();

        return $this->ask($session, $state, '');
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function answer(WhatsappFlowSession $session, array $state, int $optionId): array
    {
        $question = Question::query()->with('options')->find((int) ($state['current'] ?? 0));

        if ($question === null) {
            return $this->ask($session, $state, '');
        }

        if ($session->purpose === self::DEMO) {
            $result = QuizQuestions::grade($question, $optionId);
        } else {
            [$user, $student] = $this->child($session);

            if ($student === null || $user === null) {
                return $this->summary(AssistantMessages::noChild(), '', '');
            }

            try {
                $result = $this->questions->answer($student, $question, $optionId);
            } catch (SubscriptionRequiredException) {
                return $this->end($session, [...$state, 'current' => null], '', limited: true);
            }

            if ($result !== null) {
                QuizQuestions::spendFree($user);
            }
        }

        if ($result === null) {
            // A tap that no longer counts - show where the set is now.
            return $this->ask($session, [...$state, 'current' => null], '');
        }

        $state = [
            ...$state,
            'current' => null,
            'at' => (int) ($state['at'] ?? 0) + 1,
            'right' => (int) ($state['right'] ?? 0) + ($result['correct'] ? 1 : 0),
            'points' => (int) ($state['points'] ?? 0) + $result['points'],
        ];

        return $this->ask($session, $state, AssistantMessages::demoResult($result['correct'], $result['answer'], $result['explanation'], $result['points']));
    }

    /**
     * The next question on its own screen, or the summary.
     *
     * @param  array<string, mixed>  $state
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function ask(WhatsappFlowSession $session, array $state, string $feedback): array
    {
        $at = (int) ($state['at'] ?? 0);
        $size = QuizQuestions::setSize();
        $question = null;
        $of = $size;

        if ($session->purpose === self::DEMO) {
            $ids = array_map('intval', (array) ($state['ids'] ?? []));
            $of = count($ids);
            $question = $at < $of ? Question::query()->with('options')->find($ids[$at]) : null;
        } elseif ($at < $size) {
            [$user, $student] = $this->child($session);
            $freeLeft = $user === null ? 0 : QuizQuestions::freeLeft($user);

            if ($freeLeft === 0 || $student === null) {
                return $this->end($session, $state, $feedback, limited: $freeLeft === 0);
            }

            // Already out (BACK, or the screen asked for again): the same question.
            $current = (int) ($state['current'] ?? 0);
            $question = $current > 0 ? Question::query()->with('options')->find($current) : $this->questions->next($student);
            $of = $freeLeft === null ? $size : min($size, $at + $freeLeft);
        }

        if ($question === null) {
            return $at === 0 && $session->purpose === self::QUIZ
                ? $this->end($session, $state, AssistantMessages::quizNone(), empty: true)
                : $this->end($session, $state, $feedback);
        }

        $session->forceFill(['answers' => [...$state, 'current' => $question->id]])->save();

        return [
            'screen' => 'Q'.($at + 1),
            'data' => [
                'feedback' => $feedback,
                'has_feedback' => $feedback !== '',
                'progress' => 'Question '.($at + 1).' of '.$of,
                'question' => AssistantMessages::limit((string) $question->body, 4096),
                'options' => $question->options->map(fn ($option): array => array_filter([
                    'id' => (string) $option->id,
                    'title' => AssistantMessages::limit(QuizQuestions::letter($question, $option).') '.$option->body, 30),
                    'description' => mb_strlen((string) $option->body) > 27 ? AssistantMessages::limit((string) $option->body, 300) : null,
                ]))->values()->all(),
            ],
        ];
    }

    /**
     * The set is over: the summary screen, and the next step in the chat.
     *
     * @param  array<string, mixed>  $state
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function end(WhatsappFlowSession $session, array $state, string $feedback, bool $limited = false, bool $empty = false): array
    {
        $right = (int) ($state['right'] ?? 0);
        $at = (int) ($state['at'] ?? 0);
        $points = (int) ($state['points'] ?? 0);

        $session->forceFill(['answers' => $state, 'completed_at' => now()])->save();

        if ($session->purpose === self::DEMO) {
            $text = AssistantMessages::demoSummary($right, $at);
            $buttons = [
                ['id' => WhatsappAssistant::REGISTER, 'title' => '✍️ Register'],
                ['id' => Demo::START, 'title' => '🔁 Try again'],
            ];
        } else {
            [$user] = $this->child($session);
            $freeLeft = $limited ? 0 : ($user === null ? 0 : QuizQuestions::freeLeft($user));
            $text = $empty ? AssistantMessages::quizNone() : AssistantMessages::quizSummary($right, $at, $points, $freeLeft);
            $buttons = $empty ? [['id' => WhatsappAssistant::MENU, 'title' => 'Menu']] : ChatQuiz::nextButtons($freeLeft);
        }

        $to = $session->wa_id;
        AfterResponse::run(static function () use ($to, $text, $buttons): void {
            app(WhatsappAssistant::class)->sendButtons($to, $text, $buttons);
        });

        return $this->summary($text, $feedback, $empty ? '' : "{$right} of {$at} right");
    }

    /** @return array{screen: string, data: array<string, mixed>} */
    private function summary(string $text, string $feedback, string $score): array
    {
        return ['screen' => 'SUMMARY', 'data' => [
            'feedback' => $feedback,
            'has_feedback' => $feedback !== '',
            'score' => $score === '' ? 'All done' : $score,
            'summary' => AssistantMessages::limit($text, 4096),
        ]];
    }

    /** @return array{screen: string, data: array<string, mixed>} */
    private function start(?string $error = null): array
    {
        return ['screen' => 'START', 'data' => [
            'grades' => Grade::query()->where('is_active', true)->orderBy('number')->get()
                ->map(fn (Grade $g): array => ['id' => (string) $g->id, 'title' => 'Class '.$g->number])->all(),
            'error' => (string) $error,
            'has_error' => $error !== null,
        ]];
    }

    /** @return array{0: User|null, 1: Student|null} */
    private function child(WhatsappFlowSession $session): array
    {
        $user = $session->user_id === null ? null : User::query()->find($session->user_id);
        $student = $user?->students()->whereKey((int) (((array) $session->answers)['student_id'] ?? 0))->first();

        return [$user, $student];
    }

    /**
     * The form, as Meta's Flow JSON - one screen per question of a set, so a
     * different set size means setting the form up again.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        $count = QuizQuestions::setSize();
        $feedback = [
            'feedback' => ['type' => 'string', '__example__' => '✅ Right! +10 points'],
            'has_feedback' => ['type' => 'boolean', '__example__' => true],
        ];
        $feedbackLine = ['type' => 'TextBody', 'text' => '${data.feedback}', 'visible' => '${data.has_feedback}'];

        $routing = ['START' => ['Q1', 'SUMMARY']];
        $screens = [[
            'id' => 'START',
            'title' => 'Try questions',
            'data' => [
                'grades' => [
                    'type' => 'array',
                    'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'title' => ['type' => 'string']]],
                    '__example__' => [['id' => '4', 'title' => 'Class 4']],
                ],
                'error' => ['type' => 'string', '__example__' => ''],
                'has_error' => ['type' => 'boolean', '__example__' => false],
            ],
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                ['type' => 'TextCaption', 'text' => '${data.error}', 'visible' => '${data.has_error}'],
                ['type' => 'Dropdown', 'name' => 'grade_id', 'label' => 'Class', 'required' => true, 'data-source' => '${data.grades}'],
                ['type' => 'RadioButtonsGroup', 'name' => 'medium', 'label' => 'Medium', 'required' => true,
                    'data-source' => [['id' => 'ml', 'title' => 'Malayalam'], ['id' => 'en', 'title' => 'English']]],
                ['type' => 'Footer', 'label' => 'Start', 'on-click-action' => [
                    'name' => 'data_exchange',
                    'payload' => ['grade_id' => '${form.grade_id}', 'medium' => '${form.medium}'],
                ]],
            ]],
        ]];

        for ($i = 1; $i <= $count; $i++) {
            $routing["Q{$i}"] = $i < $count ? ['Q'.($i + 1), 'SUMMARY'] : ['SUMMARY'];
            $screens[] = [
                'id' => "Q{$i}",
                'title' => "Question {$i}",
                'data' => [
                    ...$feedback,
                    'progress' => ['type' => 'string', '__example__' => "Question {$i} of {$count}"],
                    'question' => ['type' => 'string', '__example__' => 'What is 7 × 8?'],
                    'options' => [
                        'type' => 'array',
                        'items' => ['type' => 'object', 'properties' => [
                            'id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'description' => ['type' => 'string'],
                        ]],
                        '__example__' => [['id' => '1', 'title' => 'A) 54'], ['id' => '2', 'title' => 'B) 56']],
                    ],
                ],
                'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                    $feedbackLine,
                    ['type' => 'TextSubheading', 'text' => '${data.progress}'],
                    ['type' => 'TextBody', 'text' => '${data.question}'],
                    ['type' => 'RadioButtonsGroup', 'name' => 'answer', 'label' => 'Your answer', 'required' => true, 'data-source' => '${data.options}'],
                    ['type' => 'Footer', 'label' => 'Check', 'on-click-action' => [
                        'name' => 'data_exchange',
                        'payload' => ['answer' => '${form.answer}'],
                    ]],
                ]],
            ];
        }

        $routing['SUMMARY'] = [];
        $screens[] = [
            'id' => 'SUMMARY',
            'title' => 'Your score',
            'terminal' => true,
            'success' => true,
            'data' => [
                ...$feedback,
                'score' => ['type' => 'string', '__example__' => '4 of 5 right'],
                'summary' => ['type' => 'string', '__example__' => 'Well done!'],
            ],
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                $feedbackLine,
                ['type' => 'TextHeading', 'text' => '${data.score}'],
                ['type' => 'TextBody', 'text' => '${data.summary}'],
                ['type' => 'Footer', 'label' => 'Done', 'on-click-action' => ['name' => 'complete', 'payload' => ['done' => 'yes']]],
            ]],
        ];

        return [
            'version' => '7.3',
            'data_api_version' => '3.0',
            'routing_model' => $routing,
            'screens' => $screens,
        ];
    }
}
