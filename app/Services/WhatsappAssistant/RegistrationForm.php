<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Actions\RecordSignIn;
use App\Actions\RegisterStudent;
use App\Enums\SignInMethod;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\PendingRegistration;
use App\Models\QuikpairConnection;
use App\Models\School;
use App\Models\SubDistrict;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Models\WhatsappFlowSession;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use App\Support\AfterResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Registration as a WhatsApp Flow - docs/whatsapp-assistant.md.
 *
 * definition() is the form (Meta's Flow JSON), created once at Meta through
 * QuikPair from the panel. respond() answers each screen QuikPair forwards. The
 * rules are RegisterRequest's and the account is made by RegisterStudent - this
 * is the website's sign-up in another shape, never a second set of rules.
 *
 * Who the account is for comes from our own one-time flow_token, made when the
 * form was sent to a number; nothing typed into the form can change it.
 */
final class RegistrationForm
{
    public const PURPOSE = 'register';

    /**
     * The layout definition() describes. 2 added the exam dropdown. Raise it
     * with any change to the form's screens or data, so a form set up before
     * the change keeps getting answers shaped for it.
     */
    public const VERSION = 2;

    /** Screen => the RegisterRequest fields it collects. */
    private const FIELDS = [
        'CHILD' => ['name', 'student_name', 'gender', 'dob', 'exam_category_id', 'grade_id'],
        'SCHOOL' => ['district_id', 'sub_district_id', 'school_id', 'school_name_other'],
    ];

    private const NEXT = [
        'CHILD' => 'SCHOOL',
    ];

    /**
     * Choosing a district or a sub-district on the SCHOOL screen asks us for
     * the next list at once (`on-select-action`): the fields each one settles.
     */
    private const PICKS = [
        'district' => ['district_id'],
        'sub_district' => ['district_id', 'sub_district_id'],
    ];

    /** The school dropdown's "not in the list" entry. */
    private const OTHER_SCHOOL = 'other';

    public function __construct(
        private readonly RegisterStudent $register,
        private readonly RecordSignIn $recordSignIn,
    ) {}

    /** Whether the form at Meta is this layout, rather than one set up before it. */
    public static function current(): bool
    {
        return (int) QuikpairConnection::current()?->register_flow_version >= self::VERSION;
    }

    /**
     * Send the form to a number. Only once Meta has published it - until then
     * the assistant signs families up in the chat (ChatRegistration).
     */
    public function send(QuikpairWhatsappService $send, WhatsappChat $chat): void
    {
        $connection = QuikpairConnection::current();
        $token = 'sq_'.Str::random(40);

        // A form left half-way today: what it was told about the child is kept.
        $before = WhatsappFlowSession::query()
            ->where('phone', $chat->phone)->where('purpose', self::PURPOSE)
            ->whereNull('completed_at')->where('created_at', '>', now()->subDay())
            ->latest('id')->first();

        WhatsappFlowSession::query()->create([
            'token_hash' => hash('sha256', $token),
            'purpose' => self::PURPOSE,
            'phone' => $chat->phone,
            'wa_id' => $chat->wa_id,
            'answers' => Arr::only((array) $before?->answers, self::FIELDS['CHILD']),
            'expires_at' => now()->addHours(max(1, (int) config('quiz.whatsapp_assistant.form_hours'))),
        ]);

        $send->sendFlow($chat->wa_id, AssistantMessages::registerForm(), (string) $connection?->register_meta_flow_id, $token, 'Sign up');
    }

    /**
     * One forwarded request: INIT, BACK or data_exchange, as Meta's
     * `{screen, data}`.
     *
     * @param  array<string, mixed>  $request
     * @return array{screen: string, data: array<string, mixed>}
     */
    public function respond(array $request): array
    {
        $action = strtolower((string) ($request['action'] ?? ''));
        $screen = (string) ($request['screen'] ?? 'CHILD');
        $session = WhatsappFlowSession::open((string) ($request['flow_token'] ?? ''), self::PURPOSE);

        if ($session === null) {
            // Expired, already used, or a token we never made (Meta's preview).
            $token = (string) ($request['flow_token'] ?? '');
            AfterResponse::run(static fn () => app(WhatsappAssistant::class)->formClosed($token));

            return $this->screen(array_key_exists($screen, self::FIELDS) ? $screen : 'CHILD', [], AssistantMessages::formExpired());
        }

        if ($action !== 'data_exchange') {
            return $this->screen($action === 'init' ? 'CHILD' : $screen, (array) $session->answers);
        }

        if (! array_key_exists($screen, self::FIELDS)) {
            return $this->screen('CHILD', (array) $session->answers);
        }

        $data = (array) ($request['data'] ?? []);
        $pick = (string) ($data['trigger'] ?? '');

        // The exam chosen: the same screen again, with that exam's classes.
        if ($screen === 'CHILD' && $pick === 'category') {
            return $this->pickedCategory($session, $data);
        }

        if ($screen === 'SCHOOL' && array_key_exists($pick, self::PICKS)) {
            return $this->picked($session, $pick, $data);
        }

        $answers = self::withoutClassIfNone([...(array) $session->answers, ...$this->incoming($screen, $data)]);

        $error = $this->check($answers, self::FIELDS[$screen]);

        if ($error !== null) {
            return $this->screen($screen, $answers, $error);
        }

        // The school is the last screen: no password is asked - the family
        // signs in with WhatsApp.
        if ($screen === 'SCHOOL') {
            return $this->finish($session, $answers, (string) $request['flow_token']);
        }

        $session->forceFill(['answers' => $answers])->save();

        return $this->screen(self::NEXT[$screen], $answers);
    }

    /**
     * A district or sub-district chosen: the same screen again, with the next
     * list filled in - and anything chosen under the old one cleared.
     *
     * @param  array<string, mixed>  $data
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function picked(WhatsappFlowSession $session, string $pick, array $data): array
    {
        $answers = [
            ...(array) $session->answers,
            'district_id' => is_scalar($data['district_id'] ?? null) ? (string) $data['district_id'] : null,
            'sub_district_id' => $pick === 'sub_district' && is_scalar($data['sub_district_id'] ?? null) ? (string) $data['sub_district_id'] : null,
            'school_id' => null,
        ];

        $error = $this->check($answers, self::PICKS[$pick]);

        if ($error !== null) {
            return $this->screen('SCHOOL', [...$answers, 'sub_district_id' => null], $error);
        }

        $session->forceFill(['answers' => $answers])->save();

        return $this->screen('SCHOOL', $answers);
    }

    /**
     * An exam chosen on the CHILD screen: the screen again with its classes -
     * and the names typed so far, so choosing does not wipe them.
     *
     * @param  array<string, mixed>  $data
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function pickedCategory(WhatsappFlowSession $session, array $data): array
    {
        $typed = $this->incoming('CHILD', Arr::only($data, ['parent_name', 'student_name', 'exam_category_id']));
        $answers = [...(array) $session->answers, ...$typed, 'grade_id' => null];

        $error = $this->check($answers, ['exam_category_id']);

        if ($error !== null) {
            return $this->screen('CHILD', [...$answers, 'exam_category_id' => null], $error);
        }

        $session->forceFill(['answers' => $answers])->save();

        return $this->screen('CHILD', $answers);
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function finish(WhatsappFlowSession $session, array $answers, string $token): array
    {
        $result = $this->createAccount($session->phone, $answers);

        if (is_string($result)) {
            return $this->screen('SCHOOL', $answers, $result);
        }

        $session->forceFill(['completed_at' => now(), 'user_id' => $result->id, 'answers' => null])->save();

        AfterResponse::run(static fn () => app(WhatsappAssistant::class)->welcome($result));

        return [
            'screen' => 'SUCCESS',
            'data' => ['extension_message_response' => ['params' => ['flow_token' => $token, 'registered' => 'yes']]],
        ];
    }

    /**
     * Make the account - the form's last screen and the chat's last step. The
     * number is the one the form or chat belongs to, never one typed in.
     *
     * No password is asked anywhere on WhatsApp: the account gets a random one
     * nobody knows, and the family signs in with WhatsApp (the menu's Log in,
     * or the website's and app's WhatsApp log-in) - or sets one later with
     * the menu's Reset password.
     *
     * @param  array<string, mixed>  $answers  under RegisterRequest's names
     * @return User|string the account, or what is wrong
     */
    public function createAccount(string $phone, array $answers): User|string
    {
        // Not asked, as on the website: every sign-up studies in Malayalam medium.
        $password = Str::password(24);
        $data = ['medium_preference' => 'ml', 'exam_category_id' => self::impliedCategory(),
            ...Arr::except($answers, ['password', 'password_confirmation']),
            'password' => $password, 'password_confirmation' => $password, 'phone' => $phone];
        $data = self::withoutClassIfNone($data);

        if (User::query()->where('phone', $phone)->exists()) {
            return AssistantMessages::alreadyRegistered();
        }

        $error = $this->check($data, array_keys(Arr::except($this->rules($data), ['phone_verification'])));

        if ($error !== null) {
            return $error;
        }

        return DB::transaction(function () use ($data, $phone): User {
            $fields = array_intersect_key($this->prepared($data), $this->rules($data));
            ['user' => $user, 'student' => $student] = ($this->register)($fields, 'WhatsApp');

            // WhatsApp proved the number. The token RegisterStudent made is for an
            // app that is not there - nobody holds it, so it goes.
            $user->forceFill(['phone_verified_at' => now()])->save();
            $user->tokens()->delete();
            ($this->recordSignIn)($user, $student, SignInMethod::WhatsappRegistration, 'WhatsApp');

            // A sign-up saved on the website or app for this number is done with.
            PendingRegistration::query()->where('phone', $phone)->whereNull('completed_at')->update(['details' => null]);

            return $user;
        });
    }

    /**
     * The fields this screen sent, under RegisterRequest's names.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function incoming(string $screen, array $data): array
    {
        $map = [
            'parent_name' => 'name', 'student_name' => 'student_name', 'gender' => 'gender',
            'dob' => 'dob', 'exam_category_id' => 'exam_category_id', 'grade_id' => 'grade_id',
            'district_id' => 'district_id', 'sub_district_id' => 'sub_district_id',
            'school_id' => 'school_id', 'school_name_other' => 'school_name_other',
        ];
        $out = [];

        foreach ($map as $from => $to) {
            if (array_key_exists($from, $data) && in_array($to, self::FIELDS[$screen], true)) {
                $value = is_scalar($data[$from]) ? trim((string) $data[$from]) : null;
                $out[$to] = $value === '' ? null : $value;
            }
        }

        // A dropdown's placeholder entry is no choice at all.
        foreach (['exam_category_id', 'grade_id'] as $field) {
            if (($out[$field] ?? null) === '0') {
                $out[$field] = null;
            }
        }

        // One exam open: nothing to choose, so nothing chosen - the class decides.
        if (! self::asksCategory()) {
            unset($out['exam_category_id']);
        }

        if ($screen === 'SCHOOL') {
            // Not in the list: no school id, and the typed name instead.
            if (($out['school_id'] ?? null) === self::OTHER_SCHOOL || ($out['school_id'] ?? null) === null) {
                $out['school_id'] = null;
            } else {
                $out['school_name_other'] = null;
            }
        }

        return $out;
    }

    /**
     * The first problem with these fields under the website's own rules, or null.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     */
    public function check(array $data, array $fields): ?string
    {
        $prepared = $this->prepared($data);
        $rules = Arr::only($this->rules($prepared), $fields);

        // Which exam, asked only when more than one is open for sign-up - before
        // the class, whose rules depend on it.
        $category = isset($prepared['exam_category_id']) ? (int) $prepared['exam_category_id'] : null;

        if (in_array('exam_category_id', $fields, true) && $category === null && self::asksCategory()) {
            return 'Choose an exam from the list.';
        }

        $validator = Validator::make($prepared, $rules, [
            ...(new RegisterRequest)->messages(),
            // Chosen from lists here, not typed: say so in the lists' words.
            'grade_id.required' => 'Choose a class from the list.',
            'grade_id.exists' => 'Choose a class from the list.',
            'exam_category_id.exists' => 'Choose an exam from the list.',
        ]);

        if ($validator->fails()) {
            return (string) $validator->errors()->first();
        }

        // The website's date-of-birth range: no older than 25.
        $dob = $prepared['dob'] ?? null;
        if (in_array('dob', $fields, true) && is_string($dob) && $dob !== '' && $dob < self::dobRange()['min']) {
            return 'Please check the date of birth.';
        }

        // Only the classes the website's sign-up offers - the chosen exam's,
        // and none at all for an exam without classes.
        $category ??= self::impliedCategory();

        if (in_array('grade_id', $fields, true) && ExamCategory::usesGrades($category)
            && ! self::signUpGrades($category)->contains('id', (int) ($prepared['grade_id'] ?? 0))) {
            return 'Choose a class from the list.';
        }

        return null;
    }

    /**
     * The exams open for sign-up (active and published), as the website shows
     * them - LSS alone today, while the others are "coming soon".
     *
     * @return Collection<int, ExamCategory>
     */
    public static function signUpCategories(): Collection
    {
        return ExamCategory::query()->active()->where('is_published', true)->ordered()->get()->toBase();
    }

    /** Whether sign-up asks which exam: only when there is more than one to choose. */
    public static function asksCategory(): bool
    {
        return self::signUpCategories()->count() > 1;
    }

    /**
     * The exam a sign-up is for without asking: the only one open, when it has
     * no classes. With classes the class decides, as on the website, so the
     * child moves on with their class rather than being held to one exam.
     */
    public static function impliedCategory(): ?int
    {
        $open = self::signUpCategories();

        return $open->count() === 1 && ! $open->first()->uses_grades ? (int) $open->first()->id : null;
    }

    /**
     * The classes sign-up offers: the chosen exam's, or - before one is chosen -
     * those of every exam open for sign-up; every active class if none has any.
     *
     * @return Collection<int, Grade>
     */
    public static function signUpGrades(?int $categoryId = null): Collection
    {
        $categories = $categoryId !== null ? [$categoryId] : self::signUpCategories()->pluck('id')->all();

        $grades = Grade::query()->where('is_active', true)
            ->whereIn('id', DB::table('exam_category_grade')->whereIn('exam_category_id', $categories)->select('grade_id'))
            ->orderBy('number')->get();

        if ($grades->isEmpty() && $categoryId === null) {
            $grades = Grade::query()->where('is_active', true)->orderBy('number')->get();
        }

        return $grades->values()->toBase();
    }

    /**
     * A chosen exam without classes takes no class, whatever a hidden field sent.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private static function withoutClassIfNone(array $answers): array
    {
        $category = isset($answers['exam_category_id']) && is_numeric($answers['exam_category_id']) ? (int) $answers['exam_category_id'] : null;

        if ($category !== null && ! ExamCategory::usesGrades($category)) {
            $answers['grade_id'] = null;
        }

        return $answers;
    }

    /**
     * The website's date-of-birth range: from 1 January 25 years ago to today.
     *
     * @return array{min: string, max: string}
     */
    public static function dobRange(): array
    {
        return ['min' => (now()->year - 25).'-01-01', 'max' => now()->toDateString()];
    }

    /**
     * RegisterRequest's rules for this data - the same object the website's
     * sign-up is checked with.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function rules(array $data): array
    {
        return RegisterRequest::createFrom(Request::create('/', 'POST', $data))->rules();
    }

    /**
     * What RegisterRequest does before it validates: names in capitals, ids as
     * numbers.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepared(array $data): array
    {
        foreach (['name', 'student_name', 'school_name_other'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = mb_strtoupper($data[$field]);
            }
        }

        foreach (['exam_category_id', 'grade_id', 'district_id', 'sub_district_id', 'school_id'] as $field) {
            if (is_numeric($data[$field] ?? null)) {
                $data[$field] = (int) $data[$field];
            }
        }

        return $data;
    }

    /**
     * A screen with what it needs: its lists, what was typed before, and an
     * error to show.
     *
     * @param  array<string, mixed>  $answers
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function screen(string $screen, array $answers, ?string $error = null): array
    {
        $data = ['error' => (string) $error, 'has_error' => $error !== null];

        $data += match ($screen) {
            'CHILD' => (self::current() ? $this->examAndClass($answers) : [
                // The first layout: the class list alone, no exam.
                'grades' => self::signUpGrades()
                    ->map(fn (Grade $g): array => ['id' => (string) $g->id, 'title' => 'Class '.$g->number])->values()->all(),
            ]) + [
                'dob_min' => self::dobRange()['min'],
                'dob_max' => self::dobRange()['max'],
                'parent_name' => (string) ($answers['name'] ?? ''),
                'student_name' => (string) ($answers['student_name'] ?? ''),
            ],
            default => $this->schoolLists($answers),
        };

        return ['screen' => $screen, 'data' => $data];
    }

    /**
     * The CHILD screen's exam and class dropdowns. The exam is shown only when
     * there is more than one to choose; the class only for an exam with classes,
     * listing that exam's. A hidden dropdown still holds one placeholder entry,
     * because a dropdown may not be empty.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function examAndClass(array $answers): array
    {
        $category = isset($answers['exam_category_id']) && is_numeric($answers['exam_category_id'])
            ? (int) $answers['exam_category_id'] : self::impliedCategory();
        $asks = self::asksCategory();

        // Asked, but not answered yet: no class list until the exam is known.
        $grades = ($asks && $category === null) || ! ExamCategory::usesGrades($category) ? [] : self::signUpGrades($category)
            ->map(fn (Grade $g): array => ['id' => (string) $g->id, 'title' => 'Class '.$g->number])->values()->all();

        return [
            'categories' => $asks
                ? self::signUpCategories()->map(fn (ExamCategory $c): array => ['id' => (string) $c->id, 'title' => self::categoryTitle($c)])->values()->all()
                : [['id' => '0', 'title' => 'Not needed']],
            'has_categories' => $asks,
            'exam_category_id' => $category === null ? '' : (string) $category,
            'grades' => $grades ?: [['id' => '0', 'title' => $asks && $category === null ? 'Choose the exam first' : 'Not needed']],
            'has_grades' => $grades !== [],
        ];
    }

    /** An exam's name for a list - its short name, or its name, within 30 characters. */
    public static function categoryTitle(ExamCategory $category, int $limit = 30): string
    {
        return AssistantMessages::limit((string) ($category->short_name ?: $category->translate('name') ?: $category->code), $limit);
    }

    /**
     * The SCHOOL screen's three lists. A list not reachable yet is hidden, and
     * holds one placeholder entry because a dropdown may not be empty.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function schoolLists(array $answers): array
    {
        $district = (int) ($answers['district_id'] ?? 0);
        $sub = (int) ($answers['sub_district_id'] ?? 0);

        $subs = $district === 0 ? [] : SubDistrict::query()->where('is_active', true)->where('district_id', $district)
            ->orderBy('name_en')->get()
            ->map(fn (SubDistrict $s): array => ['id' => (string) $s->id, 'title' => $this->title($s->name_en)])->all();

        $schools = $sub === 0 ? [] : [
            ...School::query()->where('is_active', true)->where('sub_district_id', $sub)->orderBy('name_en')->limit(199)->get()
                ->map(fn (School $s): array => ['id' => (string) $s->id, 'title' => $this->title($s->name_en)])->all(),
            ['id' => self::OTHER_SCHOOL, 'title' => "My school isn't listed"],
        ];

        return [
            'districts' => District::query()->where('is_active', true)->orderBy('name_en')->get()
                ->map(fn (District $d): array => ['id' => (string) $d->id, 'title' => $this->title($d->name_en)])->all(),
            'sub_districts' => $subs ?: [['id' => '0', 'title' => 'Choose a district first']],
            'has_sub_districts' => $subs !== [],
            'schools' => $schools ?: [['id' => '0', 'title' => 'Choose a sub-district first']],
            'has_schools' => $schools !== [],
        ];
    }

    /** A dropdown entry's title is at most 30 characters. */
    private function title(?string $name): string
    {
        return AssistantMessages::limit((string) $name, 30);
    }

    /**
     * The form, as Meta's Flow JSON. Sent to QuikPair (POST /flows) once; a
     * change here means setting the form up again from the panel.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        $list = fn (string $id, string $title): array => [
            'type' => 'array',
            'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'title' => ['type' => 'string']]],
            '__example__' => [['id' => $id, 'title' => $title]],
        ];
        $error = [
            'error' => ['type' => 'string', '__example__' => ''],
            'has_error' => ['type' => 'boolean', '__example__' => false],
        ];
        $errorLine = ['type' => 'TextCaption', 'text' => '${data.error}', 'visible' => '${data.has_error}'];
        $next = fn (array $fields, string $label = 'Next'): array => [
            'type' => 'Footer',
            'label' => $label,
            'on-click-action' => [
                'name' => 'data_exchange',
                'payload' => array_combine($fields, array_map(fn (string $f): string => '${form.'.$f.'}', $fields)),
            ],
        ];

        return [
            'version' => '7.3',
            'data_api_version' => '3.0',
            'routing_model' => [
                'CHILD' => ['SCHOOL'],
                'SCHOOL' => [],
            ],
            'screens' => [
                [
                    'id' => 'CHILD',
                    'title' => 'Sign up',
                    'data' => [
                        'categories' => $list('1', 'LSS'),
                        'has_categories' => ['type' => 'boolean', '__example__' => true],
                        'exam_category_id' => ['type' => 'string', '__example__' => ''],
                        'grades' => $list('4', 'Class 4'),
                        'has_grades' => ['type' => 'boolean', '__example__' => true],
                        'parent_name' => ['type' => 'string', '__example__' => ''],
                        'student_name' => ['type' => 'string', '__example__' => ''],
                        'dob_min' => ['type' => 'string', '__example__' => '2001-01-01'],
                        'dob_max' => ['type' => 'string', '__example__' => '2026-12-21'],
                        ...$error,
                    ],
                    'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                        $errorLine,
                        // Only when more than one exam is open. Choosing one asks
                        // us for its classes at once, as the district list does.
                        ['type' => 'Dropdown', 'name' => 'exam_category_id', 'label' => 'Exam', 'required' => false,
                            'data-source' => '${data.categories}', 'visible' => '${data.has_categories}',
                            'init-value' => '${data.exam_category_id}',
                            'on-select-action' => ['name' => 'data_exchange', 'payload' => [
                                'trigger' => 'category', 'exam_category_id' => '${form.exam_category_id}',
                                'parent_name' => '${form.parent_name}', 'student_name' => '${form.student_name}',
                            ]]],
                        ['type' => 'TextInput', 'name' => 'parent_name', 'label' => "Parent's name", 'input-type' => 'text',
                            'required' => true, 'init-value' => '${data.parent_name}', 'helper-text' => 'In English letters'],
                        ['type' => 'TextInput', 'name' => 'student_name', 'label' => "Child's name", 'input-type' => 'text',
                            'required' => true, 'init-value' => '${data.student_name}', 'helper-text' => 'As it should appear on certificates'],
                        ['type' => 'RadioButtonsGroup', 'name' => 'gender', 'label' => 'Your child is', 'required' => true,
                            'data-source' => [['id' => 'female', 'title' => 'A girl'], ['id' => 'male', 'title' => 'A boy']]],
                        ['type' => 'DatePicker', 'name' => 'dob', 'label' => 'Date of birth', 'required' => false,
                            'min-date' => '${data.dob_min}', 'max-date' => '${data.dob_max}', 'helper-text' => 'Optional'],
                        // Not required here: hidden for an exam without classes. The
                        // check behind Next asks for it whenever the exam has classes.
                        ['type' => 'Dropdown', 'name' => 'grade_id', 'label' => 'Class', 'required' => false,
                            'data-source' => '${data.grades}', 'visible' => '${data.has_grades}'],
                        $next(['parent_name', 'student_name', 'gender', 'dob', 'exam_category_id', 'grade_id']),
                    ]],
                ],
                [
                    // District, sub-district and school together: picking one
                    // fills in the next list at once, with no Next in between.
                    'id' => 'SCHOOL',
                    'title' => 'Your school',
                    'terminal' => true,
                    'success' => true,
                    'data' => [
                        'districts' => $list('1', 'Kozhikode'),
                        'sub_districts' => $list('1', 'Kozhikode City'),
                        'has_sub_districts' => ['type' => 'boolean', '__example__' => true],
                        'schools' => $list('1', 'GUPS Kottooli'),
                        'has_schools' => ['type' => 'boolean', '__example__' => true],
                        ...$error,
                    ],
                    'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                        $errorLine,
                        ['type' => 'Dropdown', 'name' => 'district_id', 'label' => 'District', 'required' => true,
                            'data-source' => '${data.districts}',
                            'on-select-action' => ['name' => 'data_exchange', 'payload' => [
                                'trigger' => 'district', 'district_id' => '${form.district_id}',
                            ]]],
                        ['type' => 'Dropdown', 'name' => 'sub_district_id', 'label' => 'Sub-district', 'required' => true,
                            'data-source' => '${data.sub_districts}', 'visible' => '${data.has_sub_districts}',
                            'on-select-action' => ['name' => 'data_exchange', 'payload' => [
                                'trigger' => 'sub_district', 'district_id' => '${form.district_id}', 'sub_district_id' => '${form.sub_district_id}',
                            ]]],
                        ['type' => 'Dropdown', 'name' => 'school_id', 'label' => 'School', 'required' => true,
                            'data-source' => '${data.schools}', 'visible' => '${data.has_schools}'],
                        ['type' => 'TextInput', 'name' => 'school_name_other', 'label' => 'School name', 'input-type' => 'text',
                            'required' => false, 'helper-text' => "Only if your school isn't in the list", 'visible' => '${data.has_schools}'],
                        ['type' => 'TextCaption', 'text' => 'You will log in with this WhatsApp number - no password needed.'],
                        $next(['district_id', 'sub_district_id', 'school_id', 'school_name_other'], 'Create account'),
                    ]],
                ],
            ],
        ];
    }
}
