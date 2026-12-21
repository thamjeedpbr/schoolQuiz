<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Exceptions\SubscriptionRequiredException;
use App\Models\QuikpairConnection;
use App\Models\Question;
use App\Models\QuestionOption;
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
 *  - `quiz`: a registered child's next set. The questions come from
 *    ServeQuestions and every answer goes through RecordAnswer (QuizQuestions),
 *    exactly as in the chat and the app.
 *  - `demo`: a number with no account answers five random questions, graded
 *    here and recorded nowhere.
 *
 * The whole set loads when the form opens: every question and its options go to
 * the phone at once, moving between questions happens there (`navigate`, no
 * round trip), and the answers come back together from the last question.
 * The answer key never goes to the phone, so right and wrong are shown on the
 * SUMMARY screen, for the whole set. A set can be shorter than the form (free
 * questions nearly used up, or the bank nearly empty): each question screen
 * knows whether it is the last (`end_n`) and shows Finish instead of Next.
 *
 * When a set ends the chat gets the summary and - when another set is allowed -
 * the next set's form straight away, so it is ready while the summary is read.
 */
final class QuizForm
{
    public const QUIZ = 'quiz';

    public const DEMO = 'demo';

    private const WORDS = ['ONE', 'TWO', 'THREE', 'FOUR', 'FIVE', 'SIX', 'SEVEN', 'EIGHT'];

    public function __construct(private readonly QuizQuestions $questions) {}

    /** A registered child's next set, as a form. */
    public function send(QuikpairWhatsappService $send, WhatsappChat $chat, User $user, Student $student, ?string $body = null): void
    {
        $this->open($send, $chat->phone, $chat->wa_id, self::QUIZ, $body ?? AssistantMessages::quizForm(), 'Start', $user, ['student_id' => $student->id]);
    }

    /** The free demo, as a form. */
    public function sendDemo(QuikpairWhatsappService $send, WhatsappChat $chat): void
    {
        $this->open($send, $chat->phone, $chat->wa_id, self::DEMO, AssistantMessages::demoForm(), 'Try questions');
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function open(QuikpairWhatsappService $send, string $phone, string $waId, string $purpose, string $body, string $cta, ?User $user = null, array $state = []): void
    {
        $token = 'sq_'.Str::random(40);

        WhatsappFlowSession::query()->create([
            'token_hash' => hash('sha256', $token),
            'purpose' => $purpose,
            'phone' => $phone,
            'wa_id' => $waId,
            'user_id' => $user?->id,
            'answers' => $state,
            'expires_at' => now()->addHours(max(1, (int) config('quiz.whatsapp_assistant.form_hours'))),
        ]);

        $send->sendFlow($waId, $body, (string) QuikpairConnection::current()?->quiz_meta_flow_id, $token, $cta);
    }

    /**
     * One forwarded request: INIT (or BACK) loads the set, data_exchange brings
     * the answers.
     *
     * @param  array<string, mixed>  $request
     * @return array{screen: string, data: array<string, mixed>}
     */
    public function respond(array $request): array
    {
        $token = (string) ($request['flow_token'] ?? '');
        $session = WhatsappFlowSession::open($token, self::QUIZ) ?? WhatsappFlowSession::open($token, self::DEMO);

        if ($session === null) {
            return $this->summary(AssistantMessages::formExpired(), 'All done');
        }

        $action = strtolower((string) ($request['action'] ?? ''));

        if ($action === 'data_exchange') {
            return $this->finish($session, (array) ($request['data'] ?? []));
        }

        return $this->load($session);
    }

    /**
     * The set, chosen once - opening the form again shows the same questions.
     *
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function load(WhatsappFlowSession $session): array
    {
        $state = (array) $session->answers;
        $ids = array_map('intval', (array) ($state['ids'] ?? []));

        if ($ids === []) {
            if ($session->purpose === self::DEMO) {
                $ids = QuizQuestions::demoIds();
            } else {
                [$user, $student] = $this->child($session);
                $freeLeft = $user === null ? 0 : QuizQuestions::freeLeft($user);

                if ($student === null || $freeLeft === 0) {
                    return $this->closeEarly($session, $student === null ? AssistantMessages::noChild() : AssistantMessages::quizFreeUsed(), $freeLeft === 0);
                }

                $limit = $freeLeft === null ? QuizQuestions::setSize() : min(QuizQuestions::setSize(), $freeLeft);
                $ids = array_map(fn (Question $q): int => $q->id, $this->questions->nextSet($student, $limit));
            }

            if ($ids === []) {
                return $this->closeEarly($session, $session->purpose === self::DEMO ? AssistantMessages::demoEmpty() : AssistantMessages::quizNone());
            }

            $session->forceFill(['answers' => [...$state, 'ids' => $ids]])->save();
        }

        $questions = Question::query()->with('options')->whereIn('id', $ids)->get()->keyBy('id');
        $count = count($ids);
        $data = [];

        foreach ($ids as $i => $id) {
            $n = $i + 1;
            $question = $questions->get($id);
            $data["p{$n}"] = "Question {$n} of {$count}";
            $data["q{$n}"] = AssistantMessages::limit((string) $question?->body, 4096);
            $data["o{$n}"] = $question === null ? [['id' => '0', 'title' => '-']] : $this->options($question);
            $data["e{$n}"] = $n === $count;
        }

        return ['screen' => self::screenId(1), 'data' => $data];
    }

    /**
     * The answers to the whole set: graded (the demo) or recorded like the app's
     * (a child), then the summary.
     *
     * @param  array<string, mixed>  $data
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function finish(WhatsappFlowSession $session, array $data): array
    {
        $ids = array_map('intval', (array) (((array) $session->answers)['ids'] ?? []));
        [$user, $student] = $session->purpose === self::QUIZ ? $this->child($session) : [null, null];
        $questions = Question::query()->with('options')->whereIn('id', $ids)->get()->keyBy('id');

        $lines = [];
        $right = 0;
        $answered = 0;
        $points = 0;
        $limited = false;

        foreach ($ids as $i => $id) {
            $n = $i + 1;
            $question = $questions->get($id);
            $optionId = (int) ($data["a{$n}"] ?? 0);

            if ($question === null) {
                continue;
            }

            $result = null;

            if ($session->purpose === self::DEMO) {
                $result = QuizQuestions::grade($question, $optionId);
            } elseif ($student !== null && $user !== null && ! $limited) {
                try {
                    $result = $this->questions->answer($student, $question, $optionId);
                } catch (SubscriptionRequiredException) {
                    $limited = true;
                }

                if ($result !== null) {
                    QuizQuestions::spendFree($user);
                }
            }

            if ($result === null) {
                continue;
            }

            $answered++;
            $right += $result['correct'] ? 1 : 0;
            $points += $result['points'];
            $lines[] = "{$n}. ".($result['correct']
                ? '✅ Right'.($result['points'] > 0 ? " +{$result['points']}" : '')
                : '❌ '.($result['answer'] !== null ? 'Answer: '.$result['answer'] : 'Not quite'));
        }

        $session->forceFill(['completed_at' => now()])->save();

        if ($session->purpose === self::DEMO) {
            $text = AssistantMessages::demoSummary($right, $answered);
            $this->after($session, $text, [
                ['id' => WhatsappAssistant::REGISTER, 'title' => '✍️ Register'],
                ['id' => Demo::START, 'title' => '🔁 Try again'],
            ]);
        } else {
            $freeLeft = $limited ? 0 : ($user === null ? 0 : QuizQuestions::freeLeft($user));
            $text = AssistantMessages::quizSummary($right, $answered, $points, $freeLeft);
            $this->afterSet($session, $text, $user, $student, $freeLeft);
        }

        return $this->summary(implode("\n", [...$lines, '', $text]), "{$right} of {$answered} right");
    }

    /**
     * After a child's set: the next set's form straight away when another is
     * allowed - ready by the time the summary is read - or Subscribe and Menu.
     */
    private function afterSet(WhatsappFlowSession $session, string $text, ?User $user, ?Student $student, ?int $freeLeft): void
    {
        if ($user === null || $student === null || $freeLeft === 0) {
            $this->after($session, $text, ChatQuiz::nextButtons($freeLeft));

            return;
        }

        $phone = $session->phone;
        $self = $this;

        AfterResponse::run(static function () use ($self, $phone, $text, $user, $student): void {
            $chat = WhatsappChat::query()->where('phone', $phone)->first();

            if ($chat !== null) {
                app(WhatsappAssistant::class)->send(fn (QuikpairWhatsappService $send) => $self->send($send, $chat, $user, $student, $text."\n\nReady for the next ".QuizQuestions::setSize().'?'));
            }
        });
    }

    /**
     * Buttons in the chat once the form has answered.
     *
     * @param  list<array{id: string, title: string}>  $buttons
     */
    private function after(WhatsappFlowSession $session, string $text, array $buttons): void
    {
        $to = $session->wa_id;

        AfterResponse::run(static function () use ($to, $text, $buttons): void {
            app(WhatsappAssistant::class)->sendButtons($to, $text, $buttons);
        });
    }

    /**
     * Nothing to ask (free questions spent, nothing left, no child): straight
     * to the summary screen with why.
     *
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function closeEarly(WhatsappFlowSession $session, string $why, bool $limited = false): array
    {
        $session->forceFill(['completed_at' => now()])->save();

        if ($session->purpose === self::QUIZ) {
            $this->after($session, $why, $limited ? ChatQuiz::nextButtons(0) : [['id' => WhatsappAssistant::MENU, 'title' => 'Menu']]);
        }

        return $this->summary($why, 'All done');
    }

    /**
     * Radio options: a letter and the option, its full text underneath when it
     * is too long for the title.
     *
     * @return list<array<string, string>>
     */
    private function options(Question $question): array
    {
        return $question->options->map(fn (QuestionOption $option): array => array_filter([
            'id' => (string) $option->id,
            'title' => AssistantMessages::limit(QuizQuestions::letter($question, $option).') '.$option->body, 30),
            'description' => mb_strlen((string) $option->body) > 27 ? AssistantMessages::limit((string) $option->body, 300) : null,
        ]))->values()->all();
    }

    /** @return array{screen: string, data: array<string, mixed>} */
    private function summary(string $text, string $score): array
    {
        return ['screen' => 'SUMMARY', 'data' => [
            'score' => $score,
            'summary' => AssistantMessages::limit($text, 4096),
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
     * A question screen's id. Meta allows only letters and underscores, so
     * QUESTION_ONE rather than Q1.
     */
    public static function screenId(int $n): string
    {
        return 'QUESTION_'.(self::WORDS[$n - 1] ?? 'EIGHT');
    }

    /**
     * The form, as Meta's Flow JSON - one screen per question of a set, so a
     * different set size means setting the form up again.
     *
     * Screen n holds question n and every later one (passed along by each
     * Next), and the answers so far (`a1`…). Its Footer is Finish when `e<n>`
     * says it is the set's last question, else Next.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        $count = QuizQuestions::setSize();
        $options = [
            'type' => 'array',
            'items' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'description' => ['type' => 'string'],
            ]],
            '__example__' => [['id' => '1', 'title' => 'A) 54'], ['id' => '2', 'title' => 'B) 56']],
        ];

        $routing = [];
        $screens = [];

        for ($n = 1; $n <= $count; $n++) {
            $data = [];

            // This question and every later one.
            for ($j = $n; $j <= $count; $j++) {
                $data["p{$j}"] = ['type' => 'string', '__example__' => "Question {$j} of {$count}"];
                $data["q{$j}"] = ['type' => 'string', '__example__' => 'What is 7 × 8?'];
                $data["o{$j}"] = $options;
                $data["e{$j}"] = ['type' => 'boolean', '__example__' => $j === $count];
            }

            // The answers given before this screen.
            for ($j = 1; $j < $n; $j++) {
                $data["a{$j}"] = ['type' => 'string', '__example__' => '1'];
            }

            $answers = [];
            for ($j = 1; $j < $n; $j++) {
                $answers["a{$j}"] = '${data.a'.$j.'}';
            }
            $answers["a{$n}"] = '${form.answer}';

            $finish = ['type' => 'Footer', 'label' => 'Finish', 'on-click-action' => [
                'name' => 'data_exchange',
                'payload' => $answers,
            ]];

            $footer = $finish;

            if ($n < $count) {
                $carry = $answers;
                for ($j = $n + 1; $j <= $count; $j++) {
                    foreach (['p', 'q', 'o', 'e'] as $k) {
                        $carry["{$k}{$j}"] = '${data.'.$k.$j.'}';
                    }
                }

                $footer = [
                    'type' => 'If',
                    'condition' => '${data.e'.$n.'}',
                    'then' => [$finish],
                    'else' => [['type' => 'Footer', 'label' => 'Next', 'on-click-action' => [
                        'name' => 'navigate',
                        'next' => ['type' => 'screen', 'name' => self::screenId($n + 1)],
                        'payload' => $carry,
                    ]]],
                ];
            }

            $routing[self::screenId($n)] = $n < $count ? [self::screenId($n + 1), 'SUMMARY'] : ['SUMMARY'];
            $screens[] = [
                'id' => self::screenId($n),
                'title' => "Question {$n}",
                'data' => $data,
                'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                    ['type' => 'TextSubheading', 'text' => '${data.p'.$n.'}'],
                    ['type' => 'TextBody', 'text' => '${data.q'.$n.'}'],
                    ['type' => 'RadioButtonsGroup', 'name' => 'answer', 'label' => 'Your answer', 'required' => true, 'data-source' => '${data.o'.$n.'}'],
                    $footer,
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
                'score' => ['type' => 'string', '__example__' => '4 of 5 right'],
                'summary' => ['type' => 'string', '__example__' => "1. ✅ Right +10\n2. ❌ Answer: B) 56"],
            ],
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [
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
