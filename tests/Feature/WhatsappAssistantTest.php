<?php

declare(strict_types=1);

use App\Actions\ApplyPayment;
use App\Enums\PhoneVerificationPurpose;
use App\Models\Grade;
use App\Models\Payment;
use App\Models\PhoneVerification;
use App\Models\PlanPrice;
use App\Models\QuikpairConnection;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Support\AppSettings;
use App\Support\TopperTitleText;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The WhatsApp assistant - docs/whatsapp-assistant.md. Nothing here reaches
 * WhatsApp: QuikPair is faked, and every send is read back from the fake.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    config(['whatsapp.enabled' => true, 'quiz.whatsapp_assistant.site_url' => 'https://hywill.test']);

    QuikpairConnection::query()->create([
        'api_key' => 'qp_live_test',
        'base_url' => 'https://qp.test/api/v1/whatsapp',
        'display_phone_number' => '+91 90000 00000',
        'phone_number_id' => 'PNID',
        'webhook_secret' => 'whsec_assistant',
    ]);

    Http::fake(['qp.test/*' => Http::response(['id' => 'msg_out', 'status' => 'queued'], 202)]);

    AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, true);

    test()->postJson('/api/v1/auth/register', [
        'name' => 'Reshma',
        'student_name' => 'Ammu',
        'phone' => '9847000501',
        ...registrationFields(),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => Grade::query()->where('number', 4)->value('id'),
    ])->assertCreated();

    $this->account = User::query()->where('phone', '9847000501')->firstOrFail();
});

/**
 * A signed `message.received`, the way QuikPair sends it: typed text, or a tap
 * on one of our buttons / list rows (`$tap`).
 */
function says(string $from, ?string $text = 'hi', ?string $tap = null, ?string $id = null)
{
    static $n = 0;

    $message = ['id' => $id ?? 'msg_in_'.(++$n), 'phone_number_id' => 'PNID', 'direction' => 'in', 'from' => $from];

    $message += $tap === null
        ? ['type' => 'text', 'text' => ['body' => $text]]
        : ['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => $tap, 'title' => $tap]]];

    $body = json_encode(['id' => 'evt_'.$n, 'event' => 'message.received', 'data' => ['message' => $message]]);
    $t = time();

    return test()->call('POST', '/api/v1/webhooks/quikpair', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'whsec_assistant'),
    ], $body)->assertOk();
}

/** @return list<array<string, mixed>> what we asked QuikPair to send */
function sent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $r): bool => str_ends_with($r->url(), '/messages'))
        ->map(fn (Request $r): array => $r->data())
        ->values()
        ->all();
}

/** The URL behind the link button of the last message. */
function lastLink(): string
{
    $last = collect(sent())->last();

    expect($last['interactive']['type'] ?? null)->toBe('cta_url');

    return $last['interactive']['action']['parameters']['url'];
}

function query(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return $q;
}

describe('the menu', function () {
    it('greets a registered family by the child\'s name, with a menu', function () {
        says('919847000501', 'Hi');

        $menu = sent()[0];
        $rows = collect($menu['interactive']['action']['sections'][0]['rows'])->pluck('id')->all();

        expect($menu['to'])->toBe('919847000501')
            ->and($menu['interactive']['type'])->toBe('list')
            ->and($menu['interactive']['body']['text'])->toContain('Hi Ammu!')
            ->and($menu['interactive']['body']['text'])->toContain('free trial ends')
            // On a trial: offered the plans. No titles yet: no certificate.
            ->and($rows)->toBe(['quiz', 'subscribe', 'login', 'reset']);

        expect(WhatsappChat::query()->where('phone', '9847000501')->first())
            ->user_id->toBe($this->account->id)
            ->windowOpen()->toBeTrue();
    });

    it('offers a number with no account the demo or sign-up, and mints nothing', function () {
        says('919847000999', 'hello');

        expect(collect(sent())->last()['interactive']['body']['text'])->toContain("isn't registered")
            ->and(PhoneVerification::query()->count())->toBe(0);
    });

    it('does not answer a verification code - the waiting app does', function () {
        PhoneVerification::query()->create([
            'reference' => str_repeat('a', 48),
            'purpose' => PhoneVerificationPurpose::Login,
            'method' => 'whatsapp',
            'phone' => '9847000501',
            'claim_hash' => hash('sha256', 'ABCD2345XY'),
            'expires_at' => now()->addMinutes(10),
        ]);

        says('919847000501', 'VERIFY ABCD2345XY');

        expect(sent())->toBe([])
            ->and(PhoneVerification::query()->first()->verified_at)->not->toBeNull();
    });

    it('stays silent while switched off, and while QuikPair is not connected', function () {
        AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, false);
        says('919847000501');

        // Connected, but sending switched off (WHATSAPP_ENABLED=false).
        AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, true);
        config(['whatsapp.enabled' => false]);
        says('919847000501');

        expect(sent())->toBe([]);
    });

    it('answers each message once, however often QuikPair delivers it', function () {
        says('919847000501', 'hi', id: 'msg_same');
        says('919847000501', 'hi', id: 'msg_same');

        expect(sent())->toHaveCount(1);
    });

    it('stops answering one number after the hourly cap', function () {
        config(['quiz.whatsapp_assistant.replies_per_hour' => 2]);

        foreach (range(1, 4) as $i) {
            says('919847000501');
        }

        expect(sent())->toHaveCount(2);
    });
});

describe('the links', function () {
    it('signs the family in once, from the sender\'s own number, then never again', function () {
        says('919847000501', tap: 'login');

        $url = lastLink();
        $r = query($url)['r'];

        expect($url)->toStartWith('https://hywill.test/auth/whatsapp?')
            ->and(query($url)['next'])->toBe('/app')
            ->and(collect(sent())->last()['interactive']['footer']['text'])->toBe('Works once, for 2 minutes');

        expect(PhoneVerification::query()->where('reference', $r)->first())
            ->phone->toBe('9847000501')
            ->purpose->toBe(PhoneVerificationPurpose::Login);

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->account->id)
            ->assertJsonPath('data.student.name', 'AMMU');

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertStatus(422);
    });

    it('stops working after two minutes', function () {
        says('919847000501', tap: 'login');
        $r = query(lastLink())['r'];

        $this->travel(3)->minutes();

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertStatus(422);
    });

    it('opens the plans and the certificate signed in', function () {
        says('919847000501', tap: 'subscribe');
        expect(query(lastLink())['next'])->toBe('/app/subscription');

        // No titles: nothing to open, and no link minted for it.
        $before = PhoneVerification::query()->count();
        says('919847000501', tap: 'certificate');
        expect(collect(sent())->last()['text']['body'])->toContain('No certificate right now')
            ->and(PhoneVerification::query()->count())->toBe($before);
    });

    it('sends a child who tops a board their certificate as a picture, behind a signed link', function () {
        AppSettings::set(AppSettings::CERTIFICATES_ENABLED, true);
        config(['quiz.ranking.title_min_board' => 1]);
        $student = $this->account->students()->firstOrFail();

        App\Models\LeaderboardEntry::query()->create([
            'scope' => App\Enums\RankScope::Overall, 'scope_id' => 0, 'exam_category_id' => 0, 'subject_id' => 0, 'grade_id' => 0,
            'period' => App\Enums\RankPeriod::AllTime, 'period_key' => App\Support\PeriodKey::for(App\Enums\RankPeriod::AllTime),
            'student_id' => $student->id, 'points' => 12450, 'answered' => 100, 'correct' => 90, 'accuracy' => 90, 'rank' => 1, 'computed_at' => now(),
        ]);

        says('919847000501', tap: 'certificate');
        $image = collect(sent())->last();

        expect($image['type'])->toBe('image')
            ->and($image['image']['caption'])->toContain('Congratulations')
            ->and($image['image']['link'])->toContain('/whatsapp/certificate/'.$student->id)->toContain('signature=');

        // QuikPair fetches it: a PNG, named for the child.
        $path = parse_url($image['image']['link'], PHP_URL_PATH).'?'.parse_url($image['image']['link'], PHP_URL_QUERY);
        $png = test()->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
        expect(substr((string) $png->getContent(), 0, 8))->toBe("\x89PNG\r\n\x1a\n")
            ->and($png->headers->get('Content-Disposition'))->toContain('hywill-certificate-ammu.png');

        // Without the signature, or once it has expired, nothing.
        test()->get('/whatsapp/certificate/'.$student->id)->assertForbidden();
        $this->travel(16)->minutes();
        test()->get($path)->assertForbidden();
    });

    it('lets the family choose a new password without a code', function () {
        says('919847000501', tap: 'reset');
        $q = query(lastLink());

        expect(lastLink())->toStartWith('https://hywill.test/auth/reset-password?')
            ->and($q['login'])->toBe('9847000501')
            ->and($q['via'])->toBe('whatsapp');

        // Typing two passwords takes longer than two minutes, so a reset link has ten.
        $this->travel(5)->minutes();

        test()->postJson('/api/v1/auth/reset-password', [
            'login' => $q['login'],
            'verification' => $q['verification'],
            'password' => 'brandnew1',
            'password_confirmation' => 'brandnew1',
        ])->assertOk();

        test()->postJson('/api/v1/auth/login', ['login' => '9847000501', 'password' => 'brandnew1'])->assertOk();
    });

    it('caps how many links one number can ask for', function () {
        config(['quiz.whatsapp_assistant.links_per_hour' => 2]);

        foreach (range(1, 3) as $i) {
            says('919847000501', tap: 'login');
        }

        expect(PhoneVerification::query()->count())->toBe(2)
            ->and(collect(sent())->last()['text']['body'])->toContain('a lot of links');
    });

    it('ignores what a message claims - a link only ever opens the sender\'s account', function () {
        User::factory()->create(['phone' => '9847000777']);

        says('919847000999', '9847000777', tap: 'login');

        expect(PhoneVerification::query()->count())->toBe(0)
            ->and(collect(sent())->last()['interactive']['type'])->toBe('button');
    });
});

describe('payments', function () {
    function payYearly(User $account): void
    {
        $price = PlanPrice::query()->whereRelation('plan', 'code', 'FAMILY')->where('period', 'yearly')->firstOrFail();

        test()->actingAs($account)->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $price->id])->assertOk();

        app(ApplyPayment::class)(Payment::query()->latest('id')->firstOrFail(), 'pay_wa_'.uniqid());
    }

    it('thanks a family who messaged us today, once', function () {
        says('919847000501');
        payYearly($this->account);
        app(ApplyPayment::class)(Payment::query()->latest('id')->firstOrFail(), 'pay_wa');

        $thanks = collect(sent())->where('type', 'text')->values();

        expect($thanks)->toHaveCount(1)
            ->and($thanks[0]['to'])->toBe('919847000501')
            ->and($thanks[0]['text']['body'])->toContain('Payment received')
            ->and($thanks[0]['text']['body'])->toContain('active until');
    });

    it('sends nothing outside the 24-hour window, or to a number that never wrote', function () {
        payYearly($this->account);
        expect(sent())->toBe([]);

        says('919847000501');
        $this->travel(25)->hours();
        payYearly($this->account);

        expect(collect(sent())->where('type', 'text'))->toHaveCount(0);
    });

    it('tells a paid family they are subscribed instead of selling them a plan', function () {
        payYearly($this->account);

        says('919847000501');
        $rows = collect(sent()[0]['interactive']['action']['sections'][0]['rows'])->pluck('id')->all();
        expect($rows)->not->toContain('subscribe');

        says('919847000501', tap: 'subscribe');
        expect(collect(sent())->last()['text']['body'])->toContain("You're subscribed");
    });
});

describe('the admin switch', function () {
    it('is off until an administrator turns it on, and cannot be turned on without WhatsApp', function () {
        AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, false);
        cache()->flush();
        $admin = User::factory()->admin()->create();
        $fields = ['show_answer_explanations' => 0, 'whatsapp_assistant' => 1];

        QuikpairConnection::query()->delete();
        cache()->flush();

        test()->actingAs($admin)->put(route('admin.settings.update'), $fields)
            ->assertSessionHasErrors('whatsapp_assistant');
        expect(AppSettings::whatsappAssistantChosen())->toBeFalse();
    });

    it('turns on once QuikPair is connected', function () {
        AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, false);
        $admin = User::factory()->admin()->create();

        test()->actingAs($admin)->put(route('admin.settings.update'), ['show_answer_explanations' => 0, 'whatsapp_assistant' => 1])
            ->assertSessionHasNoErrors();

        expect(AppSettings::whatsappAssistantEnabled())->toBeTrue();
    });
});

it('describes a title in the same words as the app and the website', function () {
    expect(TopperTitleText::text(['scope' => 'school', 'place' => 'GUPS Kottooli', 'period' => 'daily', 'rank' => 1]))
        ->toBe("Today's topper at GUPS Kottooli")
        ->and(TopperTitleText::inSentence(['scope' => 'district', 'place' => 'Kozhikode', 'period' => 'weekly', 'rank' => 4]))
        ->toBe('4th in Kozhikode district this week')
        ->and(TopperTitleText::text(['scope' => 'overall', 'place' => null, 'period' => 'all_time', 'rank' => 1]))
        ->toBe('The all-time topper on Hywill')
        ->and(array_map(TopperTitleText::ordinal(...), [1, 2, 3, 11, 12, 13, 21, 22, 111]))
        ->toBe(['1st', '2nd', '3rd', '11th', '12th', '13th', '21st', '22nd', '111th']);
});

/** The message QuikPair's form endpoint would forward, signed with the form's secret. */
function formScreen(array $payload, string $secret = 'flow_secret_flow_secret_flow_secret_48')
{
    $body = json_encode($payload);
    $t = time();

    return test()->call('POST', '/whatsapp/flows/register', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, $secret),
    ], $body);
}

function publishForm(): void
{
    QuikpairConnection::current()->forceFill([
        'register_flow_id' => 'flw_1',
        'register_meta_flow_id' => '1234567890',
        'register_flow_status' => 'published',
        'flow_data_secret' => 'flow_secret_flow_secret_flow_secret_48',
    ])->save();
}

describe('a number with no account', function () {
    it('is offered five free questions, or to register', function () {
        says('919847000999');

        $offer = sent()[0]['interactive'];

        expect($offer['type'])->toBe('button')
            ->and(collect($offer['action']['buttons'])->pluck('reply.id')->all())->toBe(['demo', 'register']);
    });

    it('plays five random questions at once, from any class and medium, grades them here, and records nothing', function () {
        // Any class, either medium; never premium, unchecked, group-only or pinned.
        $good = collect([
            ...App\Models\Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()->create(),
            App\Models\Question::factory()->inGrade(9)->subject('MATHS')->withOptions()->create(),
            App\Models\Question::factory()->inGrade(2)->subject('MATHS')->withOptions()->medium(App\Enums\Medium::English)->create(),
        ]);
        App\Models\Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['is_premium' => true]);
        App\Models\Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();
        App\Models\Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['is_general' => false]);

        says('919847000999', tap: 'demo');

        $right = 0;

        foreach (range(1, 5) as $i) {
            $ask = collect(sent())->last()['interactive'];
            expect($ask['body']['text'])->toContain("Question {$i} of 5");

            [, , $questionId] = explode(':', $ask['action']['sections'][0]['rows'][0]['id']);
            expect($good->pluck('id'))->toContain((int) $questionId);

            // withOptions() makes the first option the right one: answer right, then wrong, in turn.
            $row = $ask['action']['sections'][0]['rows'][$i % 2 === 1 ? 0 : 1]['id'];
            $right += $i % 2;

            says('919847000999', tap: $row);
            // Tapping the same row again counts for nothing.
            says('919847000999', tap: $row);
        }

        $texts = collect(sent())->where('type', 'text')->pluck('text.body');
        expect($texts->filter(fn ($t) => str_contains($t, 'Right!')))->toHaveCount(3)
            ->and($texts->filter(fn ($t) => str_contains($t, 'Not quite')))->toHaveCount(2);

        $summary = collect(sent())->last()['interactive'];
        expect($summary['body']['text'])->toContain("You got {$right} of 5 right")
            ->and(collect($summary['action']['buttons'])->pluck('reply.id')->all())->toBe(['register', 'demo']);

        expect(App\Models\QuestionResponse::query()->count())->toBe(0);
    });

    it('allows a few demos a day per number', function () {
        config(['quiz.whatsapp_assistant.demos_per_day' => 2]);

        foreach (range(1, 3) as $i) {
            says('919847000999', tap: 'demo');
        }

        expect(collect(sent())->last()['interactive']['body']['text'])->toContain('all the free tries for today');
    });

    it('signs a family up in the chat until the form is published - no password asked', function () {
        $school = App\Models\School::factory()->create(['name_en' => 'GUPS KOTTOOLI']);
        $grade = App\Models\Grade::query()->where('number', 4)->value('id');
        $last = fn () => collect(sent())->last();

        says('919847000999', tap: 'register');
        expect($last()['text']['body'])->toContain("parent's name");

        // The website's rules: English letters only.
        says('919847000999', 'രേഷ്മ');
        expect(collect(sent())->slice(-2)->first()['text']['body'])->toBe('Please type the name in English letters.');

        says('919847000999', 'Reshma');
        says('919847000999', 'Ammu');
        expect($last()['interactive']['type'])->toBe('button');
        says('919847000999', tap: 'reg:gender:female');

        // Date of birth: typed, checked like the website's, or skipped.
        expect($last()['interactive']['body']['text'])->toContain('date of birth');
        says('919847000999', '31-02-2016');
        expect(collect(sent())->slice(-2)->first()['text']['body'])->not->toBeEmpty();
        says('919847000999', '14-06-2016');

        // No medium asked: every sign-up is Malayalam medium, as on the website.
        says('919847000999', tap: "reg:grade:{$grade}");

        $districts = collect($last()['interactive']['action']['sections'][0]['rows'])->pluck('id');
        expect($districts)->toContain("reg:district:{$school->district_id}");
        says('919847000999', tap: "reg:district:{$school->district_id}");
        says('919847000999', tap: "reg:sub:{$school->sub_district_id}");
        expect($last()['text']['body'])->toContain("school's name");

        says('919847000999', 'kottooli');
        $rows = collect($last()['interactive']['action']['sections'][0]['rows'])->pluck('id');
        expect($rows->all())->toBe(["reg:school:{$school->id}", 'reg:school:other']);

        says('919847000999', tap: "reg:school:{$school->id}");

        $user = User::query()->where('phone', '9847000999')->firstOrFail();
        expect($user->name)->toBe('RESHMA')
            ->and($user->phone_verified_at)->not->toBeNull()
            ->and($user->students()->first())->school_id->toBe($school->id)->medium_preference->value->toBe('ml')
            ->and($user->students()->first()->dob?->toDateString())->toBe('2016-06-14');

        // "Choose a password" (a reset link for this account), then the menu.
        $choose = collect(sent())->slice(-2)->first();
        expect($choose['interactive']['type'])->toBe('cta_url')
            ->and($choose['interactive']['action']['parameters']['url'])->toContain('/auth/reset-password')
            ->and($last()['interactive']['body']['text'])->toContain('Welcome to');
    });

    it('lets a family stop signing up in the chat', function () {
        says('919847000999', tap: 'register');
        says('919847000999', 'cancel');

        expect(collect(sent())->last()['text']['body'])->toContain('Sign-up stopped')
            ->and(WhatsappChat::query()->where('phone', '9847000999')->first()->state)->not->toHaveKey('register');
    });

    it('uses the chat when the admin chose it, even with the form published', function () {
        publishForm();
        AppSettings::set(AppSettings::WHATSAPP_REGISTER_STYLE, 'chat');

        says('919847000999', tap: 'register');

        expect(collect(sent())->last()['type'])->toBe('text');
    });

    it('sends the form, with a token of ours bound to this number', function () {
        publishForm();

        says('919847000999', tap: 'register');

        $flow = collect(sent())->last()['interactive'];
        $token = $flow['action']['parameters']['flow_token'];

        expect($flow['type'])->toBe('flow')
            ->and($flow['action']['parameters']['flow_id'])->toBe('1234567890')
            ->and($flow['action']['parameters']['flow_action'])->toBe('data_exchange')
            ->and(App\Models\WhatsappFlowSession::open($token, 'register'))->phone->toBe('9847000999');
    });
});

describe('the registration form', function () {
    beforeEach(function () {
        publishForm();
        says('919847000999', tap: 'register');
        $this->token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];
        $this->school = App\Models\School::factory()->create();
        $this->grade = App\Models\Grade::query()->where('number', 4)->value('id');
    });

    function step(string $screen, array $data, ?string $token = null): array
    {
        return formScreen(['action' => 'data_exchange', 'screen' => $screen, 'data' => $data, 'flow_token' => $token ?? test()->token])
            ->assertOk()->json();
    }

    it('refuses anything not signed with the form\'s secret', function () {
        formScreen(['action' => 'INIT', 'flow_token' => $this->token], 'wrong')->assertStatus(401);
    });

    it('signs a family up, screen by screen, under the website\'s rules', function () {
        $init = formScreen(['action' => 'INIT', 'flow_token' => $this->token])->assertOk()->json();
        expect($init['screen'])->toBe('CHILD')
            ->and(collect($init['data']['grades'])->pluck('title'))->toContain('Class 4');

        // Malayalam letters in a name are refused here as on the website.
        $bad = step('CHILD', ['parent_name' => 'രേഷ്മ', 'student_name' => 'Ammu', 'gender' => 'female', 'grade_id' => (string) $this->grade, 'dob' => '2016-06-14']);
        expect($bad['screen'])->toBe('CHILD')
            ->and($bad['data']['has_error'])->toBeTrue()
            ->and($bad['data']['error'])->toBe('Please type the name in English letters.');

        $school = step('CHILD', ['parent_name' => 'Reshma', 'student_name' => 'Ammu', 'gender' => 'female', 'grade_id' => (string) $this->grade, 'dob' => '2016-06-14']);
        expect($school['screen'])->toBe('SCHOOL')
            ->and(collect($school['data']['districts'])->pluck('id'))->toContain((string) $this->school->district_id)
            ->and($school['data']['has_sub_districts'])->toBeFalse()
            ->and($school['data']['has_schools'])->toBeFalse();

        // Choosing a district fills in its sub-districts on the same screen - no Next.
        $sub = step('SCHOOL', ['trigger' => 'district', 'district_id' => (string) $this->school->district_id]);
        expect($sub['screen'])->toBe('SCHOOL')
            ->and($sub['data']['has_sub_districts'])->toBeTrue()
            ->and(collect($sub['data']['sub_districts'])->pluck('id'))->toContain((string) $this->school->sub_district_id);

        // And a sub-district its schools.
        $schools = step('SCHOOL', ['trigger' => 'sub_district', 'district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $this->school->sub_district_id]);
        expect($schools['screen'])->toBe('SCHOOL')
            ->and($schools['data']['has_schools'])->toBeTrue()
            ->and(collect($schools['data']['schools'])->pluck('id'))->toContain((string) $this->school->id)
            ->and(collect($schools['data']['schools'])->last()['id'])->toBe('other');

        // A sub-district from another district is refused.
        $elsewhere = App\Models\District::query()->create(['state_id' => $this->school->state_id, 'code' => 'ELS', 'name_en' => 'Elsewhere', 'name_ml' => 'മറ്റൊരിടം']);
        $other = App\Models\SubDistrict::query()->create(['district_id' => $elsewhere->id, 'code' => 'ELS-01', 'name_en' => 'Elsewhere One', 'name_ml' => 'മറ്റൊരിടം']);
        $wrong = step('SCHOOL', ['trigger' => 'sub_district', 'district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $other->id]);
        expect($wrong['data']['has_error'])->toBeTrue();

        expect(step('SCHOOL', [
            'district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $this->school->sub_district_id,
            'school_id' => (string) $this->school->id, 'school_name_other' => '',
        ])['screen'])->toBe('PASSWORD');

        $mismatch = step('PASSWORD', ['password' => 'secret123', 'password_confirmation' => 'secret999']);
        expect($mismatch['screen'])->toBe('PASSWORD')->and($mismatch['data']['has_error'])->toBeTrue();

        // A phone number in the form's data is ignored: the account is for the number the form went to.
        $done = step('PASSWORD', ['password' => 'secret123', 'password_confirmation' => 'secret123', 'phone' => '9847000777']);
        expect($done['screen'])->toBe('SUCCESS')
            ->and($done['data']['extension_message_response']['params']['flow_token'])->toBe($this->token);

        $user = User::query()->where('phone', '9847000999')->firstOrFail();
        $student = $user->students()->firstOrFail();

        expect($user->name)->toBe('RESHMA')
            ->and($user->phone_verified_at)->not->toBeNull()
            ->and($user->tokens()->count())->toBe(0)
            ->and($user->subscription()->first()?->isTrialing())->toBeTrue()
            ->and($student->name)->toBe('AMMU')
            ->and($student->school_id)->toBe($this->school->id)
            ->and($student->gender)->toBe('female')
            ->and(User::query()->where('phone', '9847000777')->exists())->toBeFalse();

        // Welcome, with the menu, in the chat.
        expect(collect(sent())->last()['interactive']['body']['text'])->toContain('Welcome to')->toContain('Hi Ammu!');

        test()->postJson('/api/v1/auth/login', ['login' => '9847000999', 'password' => 'secret123'])->assertOk();

        // Spent: the same form cannot make a second account.
        $again = formScreen(['action' => 'INIT', 'flow_token' => $this->token])->assertOk()->json();
        expect($again['data']['error'])->toContain('expired');
    });

    it('takes a school typed in when it is not in the list', function () {
        step('CHILD', ['parent_name' => 'Reshma', 'student_name' => 'Ammu', 'gender' => 'female', 'grade_id' => (string) $this->grade, 'dob' => '']);
        $where = ['district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $this->school->sub_district_id];

        $missing = step('SCHOOL', [...$where, 'school_id' => 'other', 'school_name_other' => '']);
        expect($missing['screen'])->toBe('SCHOOL')->and($missing['data']['has_error'])->toBeTrue();

        expect(step('SCHOOL', [...$where, 'school_id' => 'other', 'school_name_other' => 'St Marys LP'])['screen'])->toBe('PASSWORD');
        step('PASSWORD', ['password' => 'secret123', 'password_confirmation' => 'secret123']);

        expect(User::query()->where('phone', '9847000999')->firstOrFail()->students()->first())
            ->school_id->toBeNull()
            ->school_name_other->toBe('ST MARYS LP')
            ->dob->toBeNull()
            ->medium_preference->value->toBe('ml');
    });

    it('ignores the completed form arriving in the chat', function () {
        $before = count(sent());

        $body = json_encode(['id' => 'evt_nfm', 'event' => 'message.received', 'data' => ['message' => [
            'id' => 'msg_nfm', 'phone_number_id' => 'PNID', 'direction' => 'in', 'from' => '919847000999', 'type' => 'interactive',
            'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['response_json' => '{}']],
        ]]]);
        $t = time();
        test()->call('POST', '/api/v1/webhooks/quikpair', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'whsec_assistant'),
        ], $body)->assertOk();

        expect(sent())->toHaveCount($before);
    });
});

describe('setting the form up', function () {
    it('sends our form to QuikPair with where to forward it, and keeps what comes back', function () {
        Http::swap(new Illuminate\Http\Client\Factory);
        Http::fake([
            'qp.test/api/v1/whatsapp/flows' => Http::response(['id' => 'flw_new', 'meta_flow_id' => '999', 'status' => 'published', 'validation_errors' => []], 201),
            'qp.test/*' => Http::response(['id' => 'msg_out'], 202),
        ]);
        $admin = User::factory()->admin()->create();

        test()->actingAs($admin)->post(route('admin.whatsapp.forms.setup', 'register'))->assertRedirect();

        $request = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn ($r) => str_ends_with($r->url(), '/flows'));

        expect($request['data_url'])->toBe(route('whatsapp.flows.register'))
            ->and(strlen($request['data_secret']))->toBeGreaterThanOrEqual(32)
            ->and($request['flow_json']['screens'][0]['id'])->toBe('CHILD');

        expect(QuikpairConnection::current())
            ->registerFormReady()->toBeTrue()
            ->flow_data_secret->toBe($request['data_secret']);
    });

    it('declares every piece of data its screens use, and routes only to its own screens', function () {
        $form = App\Services\WhatsappAssistant\RegistrationForm::definition();
        $ids = collect($form['screens'])->pluck('id');

        foreach ($form['routing_model'] as $from => $to) {
            expect($ids)->toContain($from);
            foreach ($to as $next) {
                expect($ids)->toContain($next);
            }
        }

        foreach ($form['screens'] as $screen) {
            preg_match_all('/\$\{data\.(\w+)\}/', json_encode($screen['layout']), $m);
            foreach (array_unique($m[1]) as $key) {
                expect(array_keys($screen['data']))->toContain($key);
            }

            // Meta's limits: input labels 20 characters, footer labels 35.
            foreach ($screen['layout']['children'] as $c) {
                if (in_array($c['type'], ['TextInput', 'Dropdown'], true)) {
                    expect(mb_strlen($c['label']))->toBeLessThanOrEqual(20);
                }
                if ($c['type'] === 'Footer') {
                    expect(mb_strlen($c['label']))->toBeLessThanOrEqual(35);
                }
            }
        }

        expect(collect($form['screens'])->where('terminal', true))->toHaveCount(1);
    });

    it('turns the assistant on and off from the WhatsApp page', function () {
        AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, false);
        $admin = User::factory()->admin()->create();

        test()->actingAs($admin)->get(route('admin.whatsapp.show'))->assertOk()->assertSee('WhatsApp assistant')->assertSee('Turn the assistant on');
        test()->actingAs($admin)->post(route('admin.whatsapp.assistant'), ['on' => 1])->assertRedirect();

        expect(AppSettings::whatsappAssistantEnabled())->toBeTrue();
    });
});

/** Questions a class-4 Malayalam child can be served, first option right. */
function bank(int $count = 7): Illuminate\Support\Collection
{
    return App\Models\Question::factory()->count($count)->inGrade(4)->subject('MATHS')->withOptions()->create();
}

/** Answer whatever question is out in the chat - right when $right. */
function answerOut(bool $right = true): void
{
    $ask = collect(sent())->last()['interactive'];
    $rows = $ask['action']['sections'][0]['rows'];
    says('919847000501', tap: $rows[$right ? 0 : 1]['id']);
}

function publishQuizForm(): void
{
    QuikpairConnection::current()->forceFill([
        'quiz_flow_id' => 'flw_q',
        'quiz_meta_flow_id' => '555',
        'quiz_flow_status' => 'published',
        'flow_data_secret' => 'flow_secret_flow_secret_flow_secret_48',
    ])->save();
}

function quizScreen(string $token, array $payload): array
{
    $body = json_encode(['flow_token' => $token, ...$payload]);
    $t = time();

    return test()->call('POST', '/whatsapp/flows/quiz', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'flow_secret_flow_secret_flow_secret_48'),
    ], $body)->assertOk()->json();
}

describe('questions in the chat', function () {
    it('serves a set from the child\'s own feed and records every answer like the app', function () {
        bank();

        says('919847000501', tap: 'quiz');
        expect(collect(sent())->last()['interactive']['body']['text'])->toContain('Question 1 of 5');

        foreach (range(1, 5) as $i) {
            answerOut(right: $i !== 2);
        }

        $student = $this->account->students()->first();
        expect(App\Models\QuestionResponse::query()->where('student_id', $student->id)->count())->toBe(5)
            ->and(App\Models\QuestionResponse::query()->where('student_id', $student->id)->where('is_correct', true)->count())->toBe(4);

        $texts = collect(sent())->where('type', 'text')->pluck('text.body');
        expect($texts->first(fn ($t) => str_contains($t, 'Right!')))->toMatch('/\+\d+ points/');

        // A trial is not paid: five free questions a day, then Subscribe.
        $summary = collect(sent())->last()['interactive'];
        expect($summary['body']['text'])->toContain('4 of 5 right')
            ->and(collect($summary['action']['buttons'])->pluck('reply.id')->all())->toBe(['subscribe', 'menu']);

        says('919847000501', tap: 'quiz');
        expect(collect(sent())->last()['interactive']['body']['text'])->toContain("today's free questions");
    });

    it('ignores a second tap and an old question', function () {
        bank();
        says('919847000501', tap: 'quiz');
        $first = collect(sent())->last()['interactive']['action']['sections'][0]['rows'][0]['id'];

        says('919847000501', tap: $first);
        $count = count(sent());
        says('919847000501', tap: $first);

        expect(sent())->toHaveCount($count)
            ->and(App\Models\QuestionResponse::query()->count())->toBe(1);
    });

    it('does not count a paid family\'s questions', function () {
        payYearly($this->account);
        bank(12);

        says('919847000501', tap: 'quiz');
        foreach (range(1, 5) as $i) {
            answerOut();
        }

        expect(collect(collect(sent())->last()['interactive']['action']['buttons'])->pluck('reply.id')->all())->toBe(['quiz', 'menu']);

        says('919847000501', tap: 'quiz');
        expect(collect(sent())->last()['interactive']['body']['text'])->toContain('Question 1 of 5');
    });

    it('says so when there is nothing left to serve', function () {
        says('919847000501', tap: 'quiz');

        expect(collect(sent())->last()['interactive']['body']['text'])->toContain("You've answered everything");
    });
});

describe('the questions form', function () {
    it('shows an option too long for its list row in full underneath', function () {
        $question = App\Models\Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
        $long = 'The water evaporates and later falls back as rain';
        $question->options()->first()->update(['body' => $long]);

        $rows = App\Services\WhatsappAssistant\QuizQuestions::forChat($question->fresh(), 'q')['rows'];

        expect(mb_strlen($rows[0]['title']))->toBeLessThanOrEqual(24)
            ->and($rows[0]['description'])->toBe($long)
            ->and($rows[1])->not->toHaveKey('description');
    });

    it('loads a registered child\'s whole set at once, and records the answers like the app', function () {
        publishQuizForm();
        bank();

        says('919847000501', tap: 'quiz');
        $flow = collect(sent())->last()['interactive'];
        expect($flow['type'])->toBe('flow')->and($flow['action']['parameters']['flow_id'])->toBe('555');
        $token = $flow['action']['parameters']['flow_token'];

        // All five questions arrive with the first screen - and no answer key.
        $set = quizScreen($token, ['action' => 'INIT']);
        expect($set['screen'])->toBe('QUESTION_ONE')
            ->and(array_keys($set['data']))->toContain('q1', 'o1', 'q5', 'o5', 'e5')
            ->and($set['data']['e5'])->toBeTrue()
            ->and($set['data']['e4'])->toBeFalse()
            ->and(json_encode($set))->not->toContain('is_correct');

        // Opening it again shows the same set, not five more.
        expect(quizScreen($token, ['action' => 'INIT'])['data']['q1'])->toBe($set['data']['q1']);

        // The answers come back together from the last screen.
        $answers = [];
        foreach (range(1, 5) as $n) {
            $answers["a{$n}"] = $set['data']["o{$n}"][$n === 3 ? 1 : 0]['id'];
        }
        $summary = quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_FIVE', 'data' => $answers]);

        expect($summary['screen'])->toBe('SUMMARY')
            ->and($summary['data']['score'])->toBe('4 of 5 right')
            ->and($summary['data']['summary'])->toContain('3. ❌ Answer: A)')
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);

        // A trial's five free questions are used up: Subscribe, not another set.
        expect(collect(collect(sent())->last()['interactive']['action']['buttons'])->pluck('reply.id')->all())->toBe(['subscribe', 'menu']);

        // Finished: the same form counts for nothing more.
        expect(quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_FIVE', 'data' => $answers])['data']['summary'])
            ->toContain('expired')
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);
    });

    it('sends a paid child the next set\'s form as soon as a set ends', function () {
        payYearly($this->account);
        publishQuizForm();
        bank(12);

        says('919847000501', tap: 'quiz');
        $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];
        $set = quizScreen($token, ['action' => 'INIT']);

        quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_FIVE', 'data' => collect(range(1, 5))
            ->mapWithKeys(fn ($n) => ["a{$n}" => $set['data']["o{$n}"][0]['id']])->all()]);

        $next = collect(sent())->last()['interactive'];
        expect($next['type'])->toBe('flow')
            ->and($next['body']['text'])->toContain('5 of 5 right')->toContain('Ready for the next 5')
            ->and($next['action']['parameters']['flow_token'])->not->toBe($token);
    });

    it('shortens a set to the free questions left, ending on Finish', function () {
        publishQuizForm();
        bank();

        // Three answered on WhatsApp already today: two free questions left.
        foreach (range(1, 3) as $i) {
            App\Services\WhatsappAssistant\QuizQuestions::spendFree($this->account);
        }

        says('919847000501', tap: 'quiz');
        $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];
        $set = quizScreen($token, ['action' => 'INIT']);

        expect($set['data'])->toHaveKey('q2')->not->toHaveKey('q3')
            ->and($set['data']['p1'])->toBe('Question 1 of 2')
            ->and($set['data']['e2'])->toBeTrue();
    });

    it('plays the demo through the form - five at once, recording nothing', function () {
        publishQuizForm();
        bank();

        says('919847000999', tap: 'demo');
        $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];

        $set = quizScreen($token, ['action' => 'INIT']);
        expect($set['screen'])->toBe('QUESTION_ONE');

        $summary = quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_FIVE', 'data' => collect(range(1, 5))
            ->mapWithKeys(fn ($n) => ["a{$n}" => $set['data']["o{$n}"][0]['id']])->all()]);

        expect($summary['screen'])->toBe('SUMMARY')
            ->and($summary['data']['score'])->toBe('5 of 5 right')
            ->and(App\Models\QuestionResponse::query()->count())->toBe(0)
            ->and(collect(collect(sent())->last()['interactive']['action']['buttons'])->pluck('reply.id')->all())->toBe(['register', 'demo']);
    });

    it('uses the chat when the admin chose it', function () {
        publishQuizForm();
        AppSettings::set(AppSettings::WHATSAPP_QUIZ_STYLE, 'chat');
        bank();

        says('919847000501', tap: 'quiz');

        expect(collect(sent())->last()['interactive']['type'])->toBe('list');
    });

    it('refuses requests not signed with the forms\' secret', function () {
        publishQuizForm();
        $body = json_encode(['action' => 'INIT', 'flow_token' => 'x']);

        test()->call('POST', '/whatsapp/flows/quiz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_QUIKPAIR_SIGNATURE' => 't='.time().',v1=bad',
        ], $body)->assertStatus(401);
    });

    it('declares every piece of data its screens use, and routes only to its own screens', function () {
        $form = App\Services\WhatsappAssistant\QuizForm::definition();
        $ids = collect($form['screens'])->pluck('id');

        expect($ids->all())->toBe(['QUESTION_ONE', 'QUESTION_TWO', 'QUESTION_THREE', 'QUESTION_FOUR', 'QUESTION_FIVE', 'SUMMARY']);

        // What Meta refused before: ids and routing names of letters and underscores only.
        foreach ([...$ids, ...collect($form['routing_model'])->flatten()] as $id) {
            expect($id)->toMatch('/^[A-Za-z_]+$/');
        }

        foreach ($form['routing_model'] as $from => $to) {
            foreach ([$from, ...$to] as $id) {
                expect($ids)->toContain($id);
            }
        }

        foreach ($form['screens'] as $screen) {
            preg_match_all('/\$\{data\.(\w+)\}/', json_encode($screen['layout']), $m);
            foreach (array_unique($m[1]) as $key) {
                expect(array_keys($screen['data']))->toContain($key);
            }
        }
    });
});

describe('the admin side of the forms', function () {
    it('creates both forms on its own, recording a failure against the one that failed', function () {
        Http::swap(new Illuminate\Http\Client\Factory);
        Http::fake(function (Request $request) {
            if (! str_ends_with($request->url(), '/flows')) {
                return Http::response([], 200);
            }

            return $request['categories'] === ['SIGN_UP']
                ? Http::response(['id' => 'flw_r', 'meta_flow_id' => '1', 'status' => 'published'], 201)
                : Http::response(['error' => ['code' => 'validation_failed', 'message' => 'Use a public HTTPS address.']], 422);
        });

        app(App\Actions\Quikpair\SetUpWhatsappForms::class)->all(QuikpairConnection::current());

        $connection = QuikpairConnection::current();
        expect($connection->formReady('register'))->toBeTrue()
            ->and($connection->formReady('quiz'))->toBeFalse()
            ->and($connection->quiz_flow_errors[0]['message'])->toContain('QuikPair could not create it');
    });

    it('saves form-or-chat from the WhatsApp page', function () {
        $admin = User::factory()->admin()->create();

        test()->actingAs($admin)->get(route('admin.whatsapp.show'))->assertOk()->assertSee('Form or chat')->assertSee('Questions form');
        test()->actingAs($admin)->post(route('admin.whatsapp.assistant.style'), ['quiz' => 'chat', 'register' => 'form'])->assertRedirect();

        expect(AppSettings::whatsappPrefersForm('quiz'))->toBeFalse()
            ->and(AppSettings::whatsappPrefersForm('register'))->toBeTrue();
    });
});
