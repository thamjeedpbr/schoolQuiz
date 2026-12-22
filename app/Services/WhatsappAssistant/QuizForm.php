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
 *    exactly as in the chat and the app - or, with `daily` in the session, from
 *    today's daily quiz and through RecordDailyQuizAnswer.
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
    public function send(QuikpairWhatsappService $send, WhatsappChat $chat, User $user, Student $student, ?string $body = null, bool $daily = false): void
    {
        $this->open($send, $chat->phone, $chat->wa_id, self::QUIZ, $body ?? ($daily ? AssistantMessages::dailyForm(QuizQuestions::freeLeft($student, true) ?? 0) : AssistantMessages::quizForm()), 'Start', $user, ['student_id' => $student->id, 'daily' => $daily]);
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
            AfterResponse::run(static fn () => app(WhatsappAssistant::class)->formClosed($token));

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
                $daily = (bool) ($state['daily'] ?? false);

                if ($user === null || $student === null) {
                    return $this->closeEarly($session, AssistantMessages::noChild());
                }

                $freeLeft = QuizQuestions::freeLeft($student, $daily);

                if ($freeLeft === 0) {
                    return $this->closeEarly($session, WhatsappAssistant::nothingLeftText($student, $daily), $user, $student, $daily);
                }

                $limit = $freeLeft === null ? QuizQuestions::setSize() : min(QuizQuestions::setSize(), $freeLeft);
                $ids = array_map(fn (Question $q): int => $q->id, $this->questions->nextSet($student, $limit, $daily));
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
        $daily = (bool) (((array) $session->answers)['daily'] ?? false);
        [$user, $student] = $session->purpose === self::QUIZ ? $this->child($session) : [null, null];
        $questions = Question::query()->with('options')->whereIn('id', $ids)->get()->keyBy('id');

        $review = [];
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
                    $result = $this->questions->answer($student, $question, $optionId, $daily);
                } catch (SubscriptionRequiredException) {
                    $limited = true;
                }

                if ($result !== null) {
                    QuizQuestions::spendFree($student, $daily);
                }
            }

            if ($result === null) {
                continue;
            }

            $answered++;
            $right += $result['correct'] ? 1 : 0;
            $points += $result['points'];
            $chosen = $question->options->firstWhere('id', $optionId);
            $review[] = [
                'n' => $n,
                'question' => (string) $question->body,
                'yours' => $chosen instanceof QuestionOption ? QuizQuestions::letter($question, $chosen).') '.$chosen->body : '-',
                'answer' => $result['answer'],
                'correct' => $result['correct'],
                'points' => $result['points'],
            ];
        }

        $session->forceFill(['completed_at' => now()])->save();

        // The review stays in the chat too, before the summary and its buttons.
        if ($review !== []) {
            $this->sendText($session, AssistantMessages::review($review));
        }

        if ($session->purpose === self::DEMO) {
            $text = AssistantMessages::demoSummary($right, $answered);
            $this->after($session, $text, Demo::afterDemo($session->phone));
        } else {
            $freeLeft = $limited || $user === null ? 0 : QuizQuestions::freeLeft($student, $daily);
            $score = AssistantMessages::quizScore($right, $answered, $points);
            $text = $freeLeft === 0 && $student !== null
                ? $score."\n\n".WhatsappAssistant::nothingLeftText($student, $daily)
                : AssistantMessages::quizSummary($score, $freeLeft, $daily);
            $this->afterSet($session, $text, $score, $user, $student, $freeLeft, $daily);
        }

        return $this->summary($text, "{$right} of {$answered} right", $review);
    }

    /** A plain message in the chat once the form has answered. */
    private function sendText(WhatsappFlowSession $session, string $text): void
    {
        $to = $session->wa_id;

        AfterResponse::run(static function () use ($to, $text): void {
            app(WhatsappAssistant::class)->send(fn (QuikpairWhatsappService $send) => $send->sendText($to, $text));
        });
    }

    /**
     * After a child's set: the next set's form straight away when another is
     * allowed - ready by the time the summary is read - or Subscribe and Menu.
     */
    private function afterSet(WhatsappFlowSession $session, string $text, string $score, ?User $user, ?Student $student, ?int $freeLeft, bool $daily): void
    {
        if ($user === null || $student === null) {
            $this->after($session, $text, ChatQuiz::nextButtons($freeLeft));

            return;
        }

        if ($freeLeft === 0) {
            $this->nothingLeft($session, $user, $student, $daily, $score);

            return;
        }

        $phone = $session->phone;
        $self = $this;

        $next = min(QuizQuestions::setSize(), $freeLeft ?? PHP_INT_MAX);

        AfterResponse::run(static function () use ($self, $phone, $text, $user, $student, $daily, $next): void {
            $chat = WhatsappChat::query()->where('phone', $phone)->first();

            if ($chat !== null) {
                app(WhatsappAssistant::class)->send(fn (QuikpairWhatsappService $send) => $self->send($send, $chat, $user, $student, $text."\n\nReady for the next ".$next.'?', $daily));
            }
        });
    }

    /** Today's questions are done: when the next open, and what else there is. */
    private function nothingLeft(WhatsappFlowSession $session, User $user, Student $student, bool $daily, ?string $score = null): void
    {
        $to = $session->wa_id;

        AfterResponse::run(static function () use ($to, $user, $student, $daily, $score): void {
            $assistant = app(WhatsappAssistant::class);
            $assistant->send(fn () => $assistant->nothingLeft($to, $user, $student, $daily, $score));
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
    private function closeEarly(WhatsappFlowSession $session, string $why, ?User $user = null, ?Student $student = null, bool $daily = false): array
    {
        $session->forceFill(['completed_at' => now()])->save();

        if ($user !== null && $student !== null) {
            $this->nothingLeft($session, $user, $student, $daily);
        } elseif ($session->purpose === self::QUIZ) {
            $this->after($session, $why, [['id' => WhatsappAssistant::MENU, 'title' => 'Menu']]);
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

    /**
     * The SUMMARY screen: the score, then each question - its number and
     * whether it was right, the question, your answer, and the correct answer
     * (or that yours was it) - then the closing words. Every review slot is
     * always filled; the ones past the set are hidden.
     *
     * @param  list<array{n: int, question: string, yours: string, answer: string|null, correct: bool, points: int}>  $review
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function summary(string $text, string $score, array $review = []): array
    {
        $data = ['score' => $score, 'summary' => AssistantMessages::limit($text, 4096)];

        for ($n = 1; $n <= QuizQuestions::setSize(); $n++) {
            $item = $review[$n - 1] ?? null;
            $data["r{$n}"] = $item !== null;
            $data["r{$n}_head"] = $item === null ? '' : AssistantMessages::reviewHead($item);
            $data["r{$n}_question"] = $item === null ? '' : AssistantMessages::limit($item['question'], 4096);
            $data["r{$n}_yours"] = $item === null ? '' : AssistantMessages::limit(AssistantMessages::labelled('Your answer', $item['yours']), 4096);
            $data["r{$n}_answer"] = $item === null ? '' : AssistantMessages::limit(AssistantMessages::reviewAnswer($item), 4096);
        }

        return ['screen' => 'SUMMARY', 'data' => $data];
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

        // One review block per question: shown only for questions in the set.
        $reviewData = [];
        $reviewLayout = [];

        for ($n = 1; $n <= $count; $n++) {
            $reviewData["r{$n}"] = ['type' => 'boolean', '__example__' => true];
            $reviewData["r{$n}_head"] = ['type' => 'string', '__example__' => "Question {$n} - ✅ Correct"];
            $reviewData["r{$n}_question"] = ['type' => 'string', '__example__' => 'What is 7 × 8?'];
            $reviewData["r{$n}_yours"] = ['type' => 'string', '__example__' => 'Your answer: B) 56'];
            $reviewData["r{$n}_answer"] = ['type' => 'string', '__example__' => '✅ That is the correct answer.'];

            $reviewLayout[] = ['type' => 'TextSubheading', 'text' => '${data.r'.$n.'_head}', 'visible' => '${data.r'.$n.'}'];
            $reviewLayout[] = ['type' => 'TextBody', 'text' => '${data.r'.$n.'_question}', 'visible' => '${data.r'.$n.'}'];
            $reviewLayout[] = ['type' => 'TextBody', 'text' => '${data.r'.$n.'_yours}', 'visible' => '${data.r'.$n.'}'];
            $reviewLayout[] = ['type' => 'TextBody', 'text' => '${data.r'.$n.'_answer}', 'visible' => '${data.r'.$n.'}'];
        }

        $routing['SUMMARY'] = [];
        $screens[] = [
            'id' => 'SUMMARY',
            'title' => 'Your score',
            'terminal' => true,
            'success' => true,
            'data' => [
                'score' => ['type' => 'string', '__example__' => '4 of 5 right'],
                'summary' => ['type' => 'string', '__example__' => 'Well done! 👏'],
                ...$reviewData,
            ],
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                ['type' => 'TextHeading', 'text' => '${data.score}'],
                ...$reviewLayout,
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
