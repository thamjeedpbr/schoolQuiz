<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Actions\RegisterStudent;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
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

    /** Screen => the RegisterRequest fields it collects. */
    private const FIELDS = [
        'CHILD' => ['name', 'student_name', 'gender', 'dob', 'grade_id'],
        'SCHOOL' => ['district_id', 'sub_district_id', 'school_id', 'school_name_other'],
        'PASSWORD' => ['password'],
    ];

    private const NEXT = [
        'CHILD' => 'SCHOOL',
        'SCHOOL' => 'PASSWORD',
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

    public function __construct(private readonly RegisterStudent $register) {}

    /**
     * Send the form to a number. Only once Meta has published it - until then
     * the assistant signs families up in the chat (ChatRegistration).
     */
    public function send(QuikpairWhatsappService $send, WhatsappChat $chat): void
    {
        $connection = QuikpairConnection::current();
        $token = 'sq_'.Str::random(40);

        WhatsappFlowSession::query()->create([
            'token_hash' => hash('sha256', $token),
            'purpose' => self::PURPOSE,
            'phone' => $chat->phone,
            'wa_id' => $chat->wa_id,
            'answers' => [],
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
            return $this->screen(array_key_exists($screen, self::FIELDS) ? $screen : 'CHILD', [], AssistantMessages::formExpired());
        }

        if ($action !== 'data_exchange') {
            return $this->screen($action === 'init' ? 'CHILD' : $screen, (array) $session->answers);
        }

        if (! array_key_exists($screen, self::FIELDS)) {
            return $this->screen('CHILD', (array) $session->answers);
        }

        $data = (array) ($request['data'] ?? []);
        $pick = $screen === 'SCHOOL' ? (string) ($data['trigger'] ?? '') : '';

        if (array_key_exists($pick, self::PICKS)) {
            return $this->picked($session, $pick, $data);
        }

        $answers = [...(array) $session->answers, ...$this->incoming($screen, $data)];

        if ($screen === 'PASSWORD') {
            return $this->finish($session, $answers, (string) $request['flow_token']);
        }

        $error = $this->check($answers, self::FIELDS[$screen]);

        if ($error !== null) {
            return $this->screen($screen, $answers, $error);
        }

        // Never keep a password; everything else carries over screen to screen.
        $session->forceFill(['answers' => Arr::except($answers, ['password', 'password_confirmation'])])->save();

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
     * @param  array<string, mixed>  $answers
     * @return array{screen: string, data: array<string, mixed>}
     */
    private function finish(WhatsappFlowSession $session, array $answers, string $token): array
    {
        $result = $this->createAccount($session->phone, $answers);

        if (is_string($result)) {
            return $this->screen('PASSWORD', $answers, $result);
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
     * @param  array<string, mixed>  $answers  under RegisterRequest's names, password included
     * @return User|string the account, or what is wrong
     */
    public function createAccount(string $phone, array $answers): User|string
    {
        // Not asked, as on the website: every sign-up studies in Malayalam medium.
        $data = ['medium_preference' => 'ml', ...$answers, 'phone' => $phone];

        if (User::query()->where('phone', $phone)->exists()) {
            return AssistantMessages::alreadyRegistered();
        }

        $error = $this->check($data, array_keys(Arr::except($this->rules($data), ['phone_verification'])));

        if ($error !== null) {
            return $error;
        }

        return DB::transaction(function () use ($data): User {
            $fields = array_intersect_key($this->prepared($data), $this->rules($data));
            ['user' => $user] = ($this->register)($fields, 'WhatsApp');

            // WhatsApp proved the number. The token RegisterStudent made is for an
            // app that is not there - nobody holds it, so it goes.
            $user->forceFill(['phone_verified_at' => now()])->save();
            $user->tokens()->delete();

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
            'dob' => 'dob', 'grade_id' => 'grade_id',
            'district_id' => 'district_id', 'sub_district_id' => 'sub_district_id',
            'school_id' => 'school_id', 'school_name_other' => 'school_name_other',
            'password' => 'password', 'password_confirmation' => 'password_confirmation',
        ];
        $out = [];

        foreach ($map as $from => $to) {
            if (array_key_exists($from, $data) && in_array($to, [...self::FIELDS[$screen], 'password_confirmation'], true)) {
                $value = is_scalar($data[$from]) ? trim((string) $data[$from]) : null;
                $out[$to] = $value === '' ? null : $value;
            }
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

        $validator = Validator::make($prepared, $rules, (new RegisterRequest)->messages());

        if ($validator->fails()) {
            return (string) $validator->errors()->first();
        }

        // The website's date-of-birth range: no older than 25.
        $dob = $prepared['dob'] ?? null;
        if (in_array('dob', $fields, true) && is_string($dob) && $dob !== '' && $dob < self::dobRange()['min']) {
            return 'Please check the date of birth.';
        }

        // Only the classes the website's sign-up offers.
        if (in_array('grade_id', $fields, true) && ! self::signUpGrades()->contains('id', (int) ($prepared['grade_id'] ?? 0))) {
            return 'Choose a class from the list.';
        }

        return null;
    }

    /**
     * The classes sign-up offers - those of the exam open for sign-up, as on the
     * website (LSS, while the others are "coming soon"); every active class if
     * that exam is not there.
     *
     * @return \Illuminate\Support\Collection<int, Grade>
     */
    public static function signUpGrades(): \Illuminate\Support\Collection
    {
        $exam = ExamCategory::query()->where('code', 'LSS')->where('is_published', true)->first();
        $grades = $exam?->grades()->where('grades.is_active', true)->orderBy('number')->get();

        return ($grades !== null && $grades->isNotEmpty() ? $grades : Grade::query()->where('is_active', true)->orderBy('number')->get())
            ->values()->toBase();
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

        foreach (['grade_id', 'district_id', 'sub_district_id', 'school_id'] as $field) {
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
            'CHILD' => [
                'grades' => self::signUpGrades()
                    ->map(fn (Grade $g): array => ['id' => (string) $g->id, 'title' => 'Class '.$g->number])->values()->all(),
                'dob_min' => self::dobRange()['min'],
                'dob_max' => self::dobRange()['max'],
                'parent_name' => (string) ($answers['name'] ?? ''),
                'student_name' => (string) ($answers['student_name'] ?? ''),
            ],
            'SCHOOL' => $this->schoolLists($answers),
            default => [
                'login_hint' => 'You will log in with this WhatsApp number and this password.',
            ],
        };

        return ['screen' => $screen, 'data' => $data];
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
                'SCHOOL' => ['PASSWORD'],
                'PASSWORD' => [],
            ],
            'screens' => [
                [
                    'id' => 'CHILD',
                    'title' => 'Sign up',
                    'data' => [
                        'grades' => $list('4', 'Class 4'),
                        'parent_name' => ['type' => 'string', '__example__' => ''],
                        'student_name' => ['type' => 'string', '__example__' => ''],
                        'dob_min' => ['type' => 'string', '__example__' => '2001-01-01'],
                        'dob_max' => ['type' => 'string', '__example__' => '2026-12-21'],
                        ...$error,
                    ],
                    'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                        $errorLine,
                        ['type' => 'TextInput', 'name' => 'parent_name', 'label' => "Parent's name", 'input-type' => 'text',
                            'required' => true, 'init-value' => '${data.parent_name}', 'helper-text' => 'In English letters'],
                        ['type' => 'TextInput', 'name' => 'student_name', 'label' => "Child's name", 'input-type' => 'text',
                            'required' => true, 'init-value' => '${data.student_name}', 'helper-text' => 'As it should appear on certificates'],
                        ['type' => 'RadioButtonsGroup', 'name' => 'gender', 'label' => 'Your child is', 'required' => true,
                            'data-source' => [['id' => 'female', 'title' => 'A girl'], ['id' => 'male', 'title' => 'A boy']]],
                        ['type' => 'DatePicker', 'name' => 'dob', 'label' => 'Date of birth', 'required' => false,
                            'min-date' => '${data.dob_min}', 'max-date' => '${data.dob_max}', 'helper-text' => 'Optional'],
                        ['type' => 'Dropdown', 'name' => 'grade_id', 'label' => 'Class', 'required' => true, 'data-source' => '${data.grades}'],
                        $next(['parent_name', 'student_name', 'gender', 'dob', 'grade_id']),
                    ]],
                ],
                [
                    // District, sub-district and school together: picking one
                    // fills in the next list at once, with no Next in between.
                    'id' => 'SCHOOL',
                    'title' => 'Your school',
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
                        $next(['district_id', 'sub_district_id', 'school_id', 'school_name_other']),
                    ]],
                ],
                [
                    'id' => 'PASSWORD',
                    'title' => 'Choose a password',
                    'terminal' => true,
                    'success' => true,
                    'data' => ['login_hint' => ['type' => 'string', '__example__' => ''], ...$error],
                    'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                        $errorLine,
                        ['type' => 'TextBody', 'text' => '${data.login_hint}'],
                        ['type' => 'TextInput', 'name' => 'password', 'label' => 'Password', 'input-type' => 'password',
                            'required' => true, 'helper-text' => 'At least 6 characters'],
                        ['type' => 'TextInput', 'name' => 'password_confirmation', 'label' => 'Password again', 'input-type' => 'password', 'required' => true],
                        $next(['password', 'password_confirmation'], 'Create account'),
                    ]],
                ],
            ],
        ];
    }
}
