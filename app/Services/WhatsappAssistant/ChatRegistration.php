<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\PendingRegistration;
use App\Models\School;
use App\Models\SubDistrict;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use Illuminate\Support\Str;

/**
 * Sign-up in the chat, one question at a time - docs/whatsapp-assistant.md.
 *
 * The same fields, rules and account as the website and the WhatsApp form
 * (RegistrationForm::check() and createAccount()), asked as messages: typed
 * names, buttons and lists for the rest, and the school found by typing part of
 * its name. No password is asked, here or in the form: the family signs in
 * with WhatsApp.
 *
 * Where the family is lives in `whatsapp_chats.state['register']`. Choice ids
 * start `reg:`.
 */
final class ChatRegistration
{
    public const PREFIX = 'reg';

    /** The Cancel button under every question that wants a typed answer. */
    public const CANCEL = 'reg:cancel';

    /** Make the account from the sign-up saved on the website or app. */
    public const RESUME = 'reg:resume';

    /** Ask the question this chat stopped at again. */
    public const CARRY_ON = 'reg:continue';

    /** Forget what was given so far and sign up from the first question. */
    public const RESTART = 'reg:restart';

    /** Each step, and the RegisterRequest fields it settles. */
    private const STEPS = [
        'parent' => ['name'],
        'child' => ['student_name'],
        'gender' => ['gender'],
        'dob' => ['dob'],
        'category' => ['exam_category_id'],
        'grade' => ['grade_id'],
        'district' => ['district_id'],
        'sub_district' => ['district_id', 'sub_district_id'],
        'school_search' => [],
        'school_name' => ['district_id', 'sub_district_id', 'school_id', 'school_name_other'],
    ];

    public function __construct(
        private readonly QuikpairWhatsappService $send,
        private readonly RegistrationForm $form,
    ) {}

    public static function owns(?string $choice): bool
    {
        return str_starts_with((string) $choice, self::PREFIX.':');
    }

    /** Whether this chat is part-way through signing up. */
    public static function active(WhatsappChat $chat): bool
    {
        return isset($chat->state['register']['step']);
    }

    /** Whether anything was answered before this chat's sign-up stopped. */
    public static function unfinished(WhatsappChat $chat): bool
    {
        return self::active($chat) && ($chat->state['register']['answers'] ?? []) !== [];
    }

    /**
     * Finish a sign-up saved on the website or app. This number's own message is
     * the proof, so no code is needed. The password typed there is NOT used:
     * whoever typed it only claimed this number, and must not get a way into its
     * account.
     */
    public function resume(WhatsappChat $chat, PendingRegistration $pending): ?User
    {
        return $this->finish($chat, array_filter($pending->formDetails() ?? [], fn (mixed $v): bool => $v !== null));
    }

    public function start(WhatsappChat $chat): void
    {
        $this->go($chat, 'parent', []);
    }

    /**
     * A message while signing up: a typed answer, or a button / list tap.
     *
     * @return User|null the account, once made
     */
    public function handle(WhatsappChat $chat, ?string $choice, ?string $text): ?User
    {
        $state = (array) ($chat->state['register'] ?? []);
        $step = (string) ($state['step'] ?? '');
        $answers = (array) ($state['answers'] ?? []);

        if ($choice === self::CANCEL || ($choice === null && in_array(Str::lower(trim((string) $text)), ['cancel', 'stop'], true))) {
            $this->forget($chat);
            $this->send->sendButtons($chat->wa_id, AssistantMessages::registrationCancelled(), [
                ['id' => Demo::START, 'title' => '🎯 Try '.QuizQuestions::setSize().' questions'],
                ['id' => WhatsappAssistant::REGISTER, 'title' => '✍️ Register'],
            ]);

            return null;
        }

        if ($choice !== null) {
            [, $kind, $value] = array_pad(explode(':', $choice, 3), 3, '');

            return match ($kind) {
                'gender' => $this->settle($chat, 'gender', $answers, ['gender' => $value], 'dob'),
                // Optional, as on the website.
                'dob' => $this->go($chat, self::afterDob(), [...$answers, 'dob' => null]),
                'category' => $this->settle($chat, 'category', $answers, ['exam_category_id' => $value, 'grade_id' => null],
                    self::afterCategory(is_numeric($value) ? (int) $value : null)),
                'grade' => $this->settle($chat, 'grade', $answers, ['grade_id' => $value], 'district'),
                'districts' => $this->go($chat, 'district', $answers, (int) $value),
                'district' => $this->settle($chat, 'district', $answers, ['district_id' => $value, 'sub_district_id' => null], 'sub_district'),
                'subs' => $this->go($chat, 'sub_district', $answers, (int) $value),
                'sub' => $this->settle($chat, 'sub_district', $answers, ['sub_district_id' => $value], 'school_search'),
                'school' => $value === 'other'
                    ? $this->go($chat, 'school_name', $answers)
                    : $this->finish($chat, [...$answers, 'school_id' => $value, 'school_name_other' => null]),
                default => $this->go($chat, $step !== '' ? $step : 'parent', $answers),
            };
        }

        $text = trim((string) $text);

        return match ($step) {
            'parent' => $this->settle($chat, 'parent', $answers, ['name' => $text], 'child'),
            'child' => $this->settle($chat, 'child', $answers, ['student_name' => $text], 'gender'),
            'dob' => $this->settle($chat, 'dob', $answers, ['dob' => self::date($text)], self::afterDob()),
            'school_search' => $this->schools($chat, $answers, $text),
            'school_name' => $this->finish($chat, [...$answers, 'school_id' => null, 'school_name_other' => $text]),
            // A typed message where a tap was wanted: ask again.
            default => $this->go($chat, $step !== '' ? $step : 'parent', $answers),
        };
    }

    /**
     * Check this step's answer under the website's rules; on to the next step,
     * or the same one again with what was wrong.
     *
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $given
     */
    private function settle(WhatsappChat $chat, string $step, array $answers, array $given, string $next): null
    {
        $answers = [...$answers, ...$given];
        $error = $this->form->check($answers, self::STEPS[$step]);

        if ($error !== null) {
            $this->send->sendText($chat->wa_id, $error);

            return $this->go($chat, $step, array_diff_key($answers, $given));
        }

        return $this->go($chat, $next, $answers);
    }

    /**
     * Ask a step's question.
     *
     * @param  array<string, mixed>  $answers
     */
    private function go(WhatsappChat $chat, string $step, array $answers, int $page = 0): null
    {
        $chat->forceFill(['state' => [...($chat->state ?? []), 'register' => ['step' => $step, 'answers' => $answers]]])->save();
        $to = $chat->wa_id;

        match ($step) {
            'parent' => $this->typed($to, AssistantMessages::askParentName()),
            'child' => $this->typed($to, AssistantMessages::askChildName()),
            'gender' => $this->send->sendButtons($to, AssistantMessages::askGender(), [
                ['id' => 'reg:gender:female', 'title' => 'A girl'],
                ['id' => 'reg:gender:male', 'title' => 'A boy'],
            ]),
            'dob' => $this->send->sendButtons($to, AssistantMessages::askDob(), [
                ['id' => 'reg:dob:skip', 'title' => 'Skip'],
                ['id' => self::CANCEL, 'title' => '✖ Cancel'],
            ]),
            'category' => $this->category($to),
            'grade' => $this->list($to, AssistantMessages::askGrade(), 'Choose class',
                RegistrationForm::signUpGrades(isset($answers['exam_category_id']) ? (int) $answers['exam_category_id'] : null)->take(10)
                    ->map(fn (Grade $g): array => ['id' => 'reg:grade:'.$g->id, 'title' => 'Class '.$g->number])->values()->all()),
            'district' => $this->paged($to, AssistantMessages::askDistrict(), 'Choose district', 'district', 'districts', $page,
                District::query()->where('is_active', true)->orderBy('name_en')->get(['id', 'name_en'])->all()),
            'sub_district' => $this->paged($to, AssistantMessages::askSubDistrict(), 'Choose', 'sub', 'subs', $page,
                SubDistrict::query()->where('is_active', true)->where('district_id', (int) ($answers['district_id'] ?? 0))
                    ->orderBy('name_en')->get(['id', 'name_en'])->all()),
            'school_search' => $this->typed($to, AssistantMessages::askSchoolSearch()),
            'school_name' => $this->typed($to, AssistantMessages::askSchoolName()),
            default => null,
        };

        return null;
    }

    /**
     * After the date of birth: which exam, when more than one is open for
     * sign-up; otherwise straight on to the class, or past it.
     */
    private static function afterDob(): string
    {
        return RegistrationForm::asksCategory() ? 'category' : self::afterCategory(null);
    }

    /** After the exam: the class for an exam with classes, the district for one without. */
    private static function afterCategory(?int $categoryId): string
    {
        return ExamCategory::usesGrades($categoryId ?? RegistrationForm::impliedCategory()) ? 'grade' : 'district';
    }

    /** Which exam: buttons for up to three, a list beyond that. */
    private function category(string $to): void
    {
        $open = RegistrationForm::signUpCategories();

        if ($open->count() <= 3) {
            $this->send->sendButtons($to, AssistantMessages::askCategory(), $open
                ->map(fn (ExamCategory $c): array => ['id' => 'reg:category:'.$c->id, 'title' => RegistrationForm::categoryTitle($c, 20)])
                ->values()->all());

            return;
        }

        $this->list($to, AssistantMessages::askCategory(), 'Choose exam', $open->take(10)
            ->map(fn (ExamCategory $c): array => [
                'id' => 'reg:category:'.$c->id,
                'title' => RegistrationForm::categoryTitle($c, 24),
                'description' => AssistantMessages::limit((string) $c->translate('description'), 72),
            ])->values()->all());
    }

    /** A question answered by typing - with a Cancel button, so there is always a way out. */
    private function typed(string $to, string $text): void
    {
        $this->send->sendButtons($to, $text, [['id' => self::CANCEL, 'title' => '✖ Cancel']]);
    }

    /**
     * A typed date of birth - 14-06-2016, 14/6/2016 or 2016-06-14 - as
     * Y-m-d, or what was typed when it is not a date (the check then says so).
     */
    public static function date(string $text): string
    {
        $text = trim($text);

        if (preg_match('/^(\d{1,2})[-\/. ](\d{1,2})[-\/. ](\d{4})$/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }

        return $text;
    }

    /**
     * Schools in the chosen sub-district matching what was typed.
     *
     * @param  array<string, mixed>  $answers
     */
    private function schools(WhatsappChat $chat, array $answers, string $text): null
    {
        $words = array_filter(preg_split('/\s+/', Str::lower($text)) ?: [], fn (string $w): bool => mb_strlen($w) >= 2);
        $found = collect();

        if ($words !== []) {
            $found = School::query()->where('is_active', true)
                ->where('sub_district_id', (int) ($answers['sub_district_id'] ?? 0))
                ->where(function ($q) use ($words): void {
                    foreach ($words as $word) {
                        $q->where('name_en', 'like', '%'.addcslashes($word, '%_\\').'%');
                    }
                })
                ->orderBy('name_en')->limit(9)->get(['id', 'name_en']);
        }

        $rows = $found->map(fn (School $s): array => [
            'id' => 'reg:school:'.$s->id,
            'title' => AssistantMessages::limit((string) $s->name_en, 24),
            'description' => AssistantMessages::limit((string) $s->name_en, 72),
        ])->all();
        $rows[] = ['id' => 'reg:school:other', 'title' => 'Not listed', 'description' => 'Type the school name instead'];

        $this->list($chat->wa_id, AssistantMessages::askSchoolPick($found->count()), 'Choose school', $rows);

        return null;
    }

    /**
     * The last answer: make the account.
     *
     * @param  array<string, mixed>  $answers
     */
    private function finish(WhatsappChat $chat, array $answers): ?User
    {
        $error = $this->form->check($answers, self::STEPS['school_name']);

        if ($error !== null) {
            $this->send->sendText($chat->wa_id, $error);

            return $this->go($chat, 'school_search', $answers);
        }

        // No password: the family signs in with WhatsApp.
        $result = $this->form->createAccount($chat->phone, $answers);

        if (is_string($result)) {
            $this->forget($chat);
            $this->send->sendButtons($chat->wa_id, $result, WhatsappAssistant::menuButton());

            return null;
        }

        $this->forget($chat);

        return $result;
    }

    /**
     * A list of up to ten rows, a page at a time with "More…".
     *
     * @param  list<District|SubDistrict>  $items
     */
    private function paged(string $to, string $body, string $button, string $kind, string $pager, int $page, array $items): void
    {
        $size = max(1, min(9, (int) config('quiz.whatsapp_assistant.list_page')));
        $page = max(0, $page);
        $slice = array_slice($items, $page * $size, $size);

        $rows = array_map(fn ($item): array => [
            'id' => "reg:{$kind}:{$item->id}",
            'title' => AssistantMessages::limit((string) $item->name_en, 24),
        ], $slice);

        if (count($items) > ($page + 1) * $size) {
            $rows[] = ['id' => "reg:{$pager}:".($page + 1), 'title' => 'More…'];
        } elseif ($page > 0) {
            $rows[] = ['id' => "reg:{$pager}:0", 'title' => 'Back to the start'];
        }

        $this->list($to, $body, $button, $rows);
    }

    /** @param  list<array<string, string>>  $rows */
    private function list(string $to, string $body, string $button, array $rows): void
    {
        $this->send->sendList($to, $body, [['title' => 'Choose', 'rows' => $rows]], ['button' => $button]);
    }

    private function forget(WhatsappChat $chat): void
    {
        $state = (array) ($chat->state ?? []);
        unset($state['register']);
        $chat->forceFill(['state' => $state])->save();
    }
}
