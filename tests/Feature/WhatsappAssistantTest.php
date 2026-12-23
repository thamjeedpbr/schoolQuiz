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
use App\Enums\SubscriptionStatus;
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

    // Uploads (POST /media) give a med_ id - or fail, when a test says the key
    // was made before media:write was asked for.
    Http::fake(fn (Request $r) => str_ends_with($r->url(), '/media')
        ? (config('testing.quikpair_media_refused')
            ? Http::response(['error' => ['code' => 'forbidden', 'message' => 'This key cannot do that.']], 403)
            : Http::response(['id' => 'med_cert', 'mime' => 'image/png', 'size' => 1], 201))
        : Http::response(['id' => 'msg_out', 'status' => 'queued'], 202));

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
/**
 * A message from $from: text, a tap ($tap), or any other kind ($raw: the
 * message's type and its content, e.g. ['type' => 'image', 'image' => […]]).
 *
 * @param  array<string, mixed>|null  $raw
 */
function says(string $from, ?string $text = 'hi', ?string $tap = null, ?string $id = null, ?array $raw = null)
{
    static $n = 0;

    $message = ['id' => $id ?? 'msg_in_'.(++$n), 'phone_number_id' => 'PNID', 'direction' => 'in', 'from' => $from];

    $message += $raw ?? ($tap === null
        ? ['type' => 'text', 'text' => ['body' => $text]]
        : ['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => $tap, 'title' => $tap]]]);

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

/** The account's child, first of all of Hywill for all time, with certificates on. */
function topOfHywill(User $account): App\Models\Student
{
    AppSettings::set(AppSettings::CERTIFICATES_ENABLED, true);
    config(['quiz.ranking.title_min_board' => 1]);
    $student = $account->students()->firstOrFail();

    App\Models\LeaderboardEntry::query()->create([
        'scope' => App\Enums\RankScope::Overall, 'scope_id' => 0, 'exam_category_id' => App\Models\ExamCategory::boardId($student->exam_category_id), 'subject_id' => 0, 'grade_id' => 0,
        'period' => App\Enums\RankPeriod::AllTime, 'period_key' => App\Support\PeriodKey::for(App\Enums\RankPeriod::AllTime),
        'student_id' => $student->id, 'points' => 12450, 'answered' => 100, 'correct' => 90, 'accuracy' => 90, 'rank' => 1, 'computed_at' => now(),
    ]);

    return $student;
}

/** A message's words - a plain text's body, or a button or list message's. */
function bodyOf(array $message): string
{
    return (string) ($message['text']['body'] ?? $message['interactive']['body']['text'] ?? '');
}

/**
 * Whether a message is the menu - a list whose button opens the options at
 * once - with the Daily Quiz among them, which every child has.
 */
function isMenu(array $message): bool
{
    return ($message['interactive']['type'] ?? null) === 'list'
        && $message['interactive']['action']['button'] === '☰ Menu'
        && in_array('daily', collect($message['interactive']['action']['sections'][0]['rows'])->pluck('id')->all(), true);
}

/**
 * Whether a message is the way to subscribe once today's free questions are
 * spent: one button that signs the family in on the subscription page.
 */
function isSubscribeLink(array $message): bool
{
    $action = $message['interactive']['action'] ?? [];

    return ($message['interactive']['type'] ?? null) === 'cta_url'
        && ($action['parameters']['display_text'] ?? null) === '⭐ Subscribe'
        && str_contains((string) ($action['parameters']['url'] ?? ''), 'next=%2Fapp%2Fsubscription');
}

/** @return list<string> the ids of a button message's buttons */
function buttonIds(array $message): array
{
    return collect($message['interactive']['action']['buttons'] ?? [])->pluck('reply.id')->all();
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
            ->and($rows)->toBe(['daily', 'subscribe', 'login', 'reset']);

        expect(WhatsappChat::query()->where('phone', '9847000501')->first())
            ->user_id->toBe($this->account->id)
            ->windowOpen()->toBeTrue();
    });

    it('offers a number with no account the demo or sign-up, and mints nothing', function () {
        says('919847000999', 'hello');

        expect(collect(sent())->last()['interactive']['body']['text'])->toContain("isn't registered")
            ->and(PhoneVerification::query()->count())->toBe(0);
    });

    it('answers a verification code with only the verified reply, never the menu', function () {
        PhoneVerification::query()->create([
            'reference' => str_repeat('a', 48),
            'purpose' => PhoneVerificationPurpose::Login,
            'method' => 'whatsapp',
            'phone' => '9847000501',
            'claim_hash' => hash('sha256', 'ABCD2345XY'),
            'expires_at' => now()->addMinutes(10),
        ]);

        says('919847000501', 'VERIFY ABCD2345XY');

        expect(sent())->toHaveCount(1)
            ->and(sent()[0]['interactive']['type'])->toBe('cta_url')
            ->and(sent()[0]['interactive']['action']['parameters']['display_text'])->toBe('Open app')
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
            ->and(collect(sent())->last()['interactive']['footer']['text'])->toBe('Works once, for 1 hour');

        expect(PhoneVerification::query()->where('reference', $r)->first())
            ->phone->toBe('9847000501')
            ->purpose->toBe(PhoneVerificationPurpose::Login);

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->account->id)
            ->assertJsonPath('data.student.name', 'AMMU');

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertStatus(422);
    });

    it('still works after 59 minutes', function () {
        says('919847000501', tap: 'login');
        $r = query(lastLink())['r'];

        $this->travel(59)->minutes();

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertOk();
    });

    it('stops working after an hour', function () {
        says('919847000501', tap: 'login');
        $r = query(lastLink())['r'];

        $this->travel(61)->minutes();

        test()->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertStatus(422);
    });

    it('opens the plans and the certificate signed in', function () {
        says('919847000501', tap: 'subscribe');
        // Opened on the child the chat is playing as: each child has their own plan.
        expect(query(lastLink())['next'])->toStartWith('/app/subscription?student=');

        // No titles: nothing to open, and no link minted for it.
        $before = PhoneVerification::query()->count();
        says('919847000501', tap: 'certificate');
        expect(bodyOf(collect(sent())->last()))->toContain('No certificate right now')
            ->and(isMenu(collect(sent())->last()))->toBeTrue()
            ->and(PhoneVerification::query()->count())->toBe($before);
    });

    it('uploads a top child\'s certificate and sends the picture, then buttons to carry on', function () {
        $student = topOfHywill($this->account);
        $before = count(sent());

        says('919847000501', tap: 'certificate');

        // The PNG went to QuikPair's upload - nothing for WhatsApp to fetch from us.
        $upload = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])
            ->first(fn (Request $r): bool => str_ends_with($r->url(), '/media'));
        expect($upload)->not->toBeNull()
            ->and($upload->body())->toContain("\x89PNG")->toContain('hywill-certificate-ammu.png');

        // Then the picture by its id, with the congratulations as its caption…
        [$picture, $next] = array_slice(sent(), $before);
        expect($picture['type'])->toBe('image')
            ->and($picture['image'])->toBe(['id' => 'med_cert', 'caption' => $picture['image']['caption']])
            ->and($picture['image']['caption'])->toContain('Congratulations');

        // …and a message of its own with the way on.
        expect(bodyOf($next))->toContain('forward it to family')
            ->and(isMenu($next))->toBeTrue();
    });

    it('sends the certificate by a signed link when the key cannot upload, and still the buttons', function () {
        config(['testing.quikpair_media_refused' => true]);
        $student = topOfHywill($this->account);
        $before = count(sent());

        says('919847000501', tap: 'certificate');

        [$picture, $next] = array_slice(sent(), $before);
        $link = $picture['image']['link'];
        expect($picture['type'])->toBe('image')
            ->and($link)->toStartWith('https://')->toContain('/whatsapp/certificate/'.$student->id)->toContain('signature=')
            ->and(isMenu($next))->toBeTrue();

        // A PNG, named for the child - over http or https alike, because only
        // the path and query are signed.
        $path = parse_url($link, PHP_URL_PATH).'?'.parse_url($link, PHP_URL_QUERY);
        test()->get('http://schoolquiz.test'.$path)->assertOk();
        test()->get('https://quiz.example.test'.$path)->assertOk();
        $png = test()->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
        expect(substr((string) $png->getContent(), 0, 8))->toBe("\x89PNG\r\n\x1a\n")
            ->and($png->headers->get('Content-Disposition'))->toContain('hywill-certificate-ammu.png');

        // Without the signature, with it changed, or once it has expired, nothing.
        test()->get(str_replace('signature=', 'signature=0', $path))->assertForbidden();
        test()->get('/whatsapp/certificate/'.$student->id)->assertForbidden();
        $this->travel(16)->minutes();
        test()->get($path)->assertForbidden();
    });

    it('sends the same top certificate the app shows first, when the child holds several', function () {
        AppSettings::set(AppSettings::CERTIFICATES_ENABLED, true);
        config(['quiz.ranking.title_min_board' => 1]);
        $student = $this->account->students()->firstOrFail();
        $entry = fn (App\Enums\RankScope $scope, int $scopeId, App\Enums\RankPeriod $period, int $rank) => App\Models\LeaderboardEntry::query()->create([
            'scope' => $scope, 'scope_id' => $scopeId, 'exam_category_id' => App\Models\ExamCategory::boardId($student->exam_category_id), 'subject_id' => 0, 'grade_id' => 0,
            'period' => $period, 'period_key' => App\Support\PeriodKey::for($period),
            'student_id' => $student->id, 'points' => 500, 'answered' => 50, 'correct' => 40, 'accuracy' => 80, 'rank' => $rank, 'computed_at' => now(),
        ]);

        // 3rd on all of Hywill this month, but first in the school today: first places come first.
        $entry(App\Enums\RankScope::Overall, 0, App\Enums\RankPeriod::Monthly, 3);
        $entry(App\Enums\RankScope::School, (int) $student->school_id, App\Enums\RankPeriod::Daily, 1);

        $first = actingAsStudent($student)->getJson('/api/v1/me/top-ranks')->json('data.titles.0');
        expect($first)->not->toBeNull();

        says('919847000501', tap: 'certificate');
        $caption = collect(sent())->firstWhere('type', 'image')['image']['caption'];

        expect($caption)->toContain("You're ".TopperTitleText::inSentence($first).'.')
            ->and($caption)->toContain("today's topper");
    });

    it('answers any kind of message with the menu - a photo, a voice note, a sticker - never silence', function () {
        foreach ([
            ['type' => 'image', 'image' => ['id' => 'm1', 'mime_type' => 'image/jpeg']],
            ['type' => 'audio', 'audio' => ['id' => 'm2', 'mime_type' => 'audio/ogg']],
            ['type' => 'location', 'location' => ['latitude' => 11.25, 'longitude' => 75.78]],
        ] as $raw) {
            $before = count(sent());
            says('919847000501', raw: $raw);

            expect(array_slice(sent(), $before))->toHaveCount(1)
                ->and(isMenu(collect(sent())->last()))->toBeTrue();
        }

        // A number with no account: Try questions or Register.
        says('919847000999', raw: ['type' => 'sticker', 'sticker' => ['id' => 'm3', 'mime_type' => 'image/webp']]);
        expect(buttonIds(collect(sent())->last()))->toBe(['demo', 'register']);

        // An emoji reaction to one of our messages is not a message: nothing.
        $before = count(sent());
        says('919847000501', raw: ['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.x', 'emoji' => '👍']]);
        expect(sent())->toHaveCount($before);
    });

    it('lets the family choose a new password without a code', function () {
        says('919847000501', tap: 'reset');
        $q = query(lastLink());

        expect(lastLink())->toStartWith('https://hywill.test/auth/reset-password?')
            ->and($q['login'])->toBe('9847000501')
            ->and($q['via'])->toBe('whatsapp');

        // Good for the hour, like every link we send.
        $this->travel(55)->minutes();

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
            ->and(bodyOf(collect(sent())->last()))->toContain('a lot of links')
            ->and(isMenu(collect(sent())->last()))->toBeTrue();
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

        $thanks = collect(sent())->filter(fn (array $m): bool => str_contains($m['interactive']['body']['text'] ?? '', 'Payment received'))->values();

        expect($thanks)->toHaveCount(1)
            ->and($thanks[0]['to'])->toBe('919847000501')
            ->and($thanks[0]['interactive']['body']['text'])->toContain('active until')
            // The menu itself: its button opens the options at once.
            ->and(isMenu($thanks[0]))->toBeTrue();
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
        expect(bodyOf(collect(sent())->last()))->toContain("You're subscribed");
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

function publishForm(?int $version = App\Services\WhatsappAssistant\RegistrationForm::VERSION): void
{
    QuikpairConnection::current()->forceFill([
        'register_flow_id' => 'flw_1',
        'register_meta_flow_id' => '1234567890',
        'register_flow_status' => 'published',
        'register_flow_version' => $version,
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
            // Today's one demo is used: Register is all there is to tap.
            ->and(collect($summary['action']['buttons'])->pluck('reply.id')->all())->toBe(['register']);

        expect(App\Models\QuestionResponse::query()->count())->toBe(0);

        // Hello again, the same day: Register only - no second free set.
        says('919847000999', 'hi');
        expect(buttonIds(collect(sent())->last()))->toBe(['register']);
    });

    it('allows one demo a day per number, then only Register - and another the next day', function () {
        bank();

        says('919847000999', tap: 'demo');
        says('919847000999', tap: 'demo');

        expect(bodyOf(collect(sent())->last()))->toContain("That's today's free questions. Register")
            ->and(buttonIds(collect(sent())->last()))->toBe(['register']);

        // A new day in India: five more to try.
        $this->travelTo(now()->addDay()->startOfDay()->addHour());
        says('919847000999', 'hi');
        expect(buttonIds(collect(sent())->last()))->toBe(['demo', 'register']);
    });

    it('signs a family up in the chat until the form is published - no password asked', function () {
        $school = App\Models\School::factory()->create(['name_en' => 'GUPS KOTTOOLI']);
        $grade = App\Models\Grade::query()->where('number', 4)->value('id');
        $last = fn () => collect(sent())->last();

        says('919847000999', tap: 'register');
        expect(bodyOf($last()))->toContain("parent's name");

        // The website's rules: English letters only.
        says('919847000999', 'രേഷ്മ');
        expect(bodyOf(collect(sent())->slice(-2)->first()))->toBe('Please type the name in English letters.');

        says('919847000999', 'Reshma');
        says('919847000999', 'Ammu');
        expect($last()['interactive']['type'])->toBe('button');
        says('919847000999', tap: 'reg:gender:female');

        // Date of birth: typed, checked like the website's, or skipped.
        expect($last()['interactive']['body']['text'])->toContain('date of birth');
        says('919847000999', '31-02-2016');
        expect(bodyOf(collect(sent())->slice(-2)->first()))->not->toBeEmpty();
        says('919847000999', '14-06-2016');

        // No medium asked: every sign-up is Malayalam medium, as on the website.
        says('919847000999', tap: "reg:grade:{$grade}");

        $districts = collect($last()['interactive']['action']['sections'][0]['rows'])->pluck('id');
        expect($districts)->toContain("reg:district:{$school->district_id}");
        says('919847000999', tap: "reg:district:{$school->district_id}");
        says('919847000999', tap: "reg:sub:{$school->sub_district_id}");
        expect(bodyOf($last()))->toContain("school's name");

        says('919847000999', 'kottooli');
        $rows = collect($last()['interactive']['action']['sections'][0]['rows'])->pluck('id');
        expect($rows->all())->toBe(["reg:school:{$school->id}", 'reg:school:other']);

        says('919847000999', tap: "reg:school:{$school->id}");

        $user = User::query()->where('phone', '9847000999')->firstOrFail();
        expect($user->name)->toBe('RESHMA')
            ->and($user->phone_verified_at)->not->toBeNull()
            ->and($user->students()->first())->school_id->toBe($school->id)->medium_preference->value->toBe('ml')
            ->and($user->students()->first()->dob?->toDateString())->toBe('2016-06-14');

        // Ready - no password needed - with the app one tap away, then the
        // menu to carry on here.
        $ready = collect(sent())->slice(-2)->first();
        expect(bodyOf($ready))->toContain('Welcome to')->toContain('no password needed')
            ->and($ready['interactive']['action']['parameters']['display_text'])->toBe('Open app')
            ->and(isMenu($last()))->toBeTrue()
            ->and(bodyOf($last()))->toContain('carry on right here');

        test()->postJson('/api/v1/auth/phone/login', [
            'reference' => query($ready['interactive']['action']['parameters']['url'])['r'],
        ])->assertOk()->assertJsonPath('data.user.id', $user->id);
    });

    it('lets a family stop signing up in the chat', function () {
        says('919847000999', tap: 'register');
        says('919847000999', 'cancel');

        expect(bodyOf(collect(sent())->last()))->toContain('Sign-up stopped')
            ->and(buttonIds(collect(sent())->last()))->toBe(['demo', 'register'])
            ->and(WhatsappChat::query()->where('phone', '9847000999')->first()->state)->not->toHaveKey('register');

        // Or with the Cancel button under any typed question.
        says('919847000999', tap: 'register');
        says('919847000999', 'Reshma');
        expect(buttonIds(collect(sent())->last()))->toBe(['reg:cancel']);
        says('919847000999', tap: 'reg:cancel');
        expect(bodyOf(collect(sent())->last()))->toContain('Sign-up stopped')
            ->and(WhatsappChat::query()->where('phone', '9847000999')->first()->state)->not->toHaveKey('register');
    });

    it('uses the chat when the admin chose it, even with the form published', function () {
        publishForm();
        AppSettings::set(AppSettings::WHATSAPP_REGISTER_STYLE, 'chat');

        says('919847000999', tap: 'register');

        // The chat's first question: typed, with a Cancel button.
        expect(bodyOf(collect(sent())->last()))->toContain("parent's name")
            ->and(buttonIds(collect(sent())->last()))->toBe(['reg:cancel']);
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

        // The school is the last screen - no password is asked. A phone number
        // in the form's data is ignored: the account is for the number the form went to.
        $done = step('SCHOOL', [
            'district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $this->school->sub_district_id,
            'school_id' => (string) $this->school->id, 'school_name_other' => '', 'phone' => '9847000777',
        ]);
        expect($done['screen'])->toBe('SUCCESS')
            ->and($done['data']['extension_message_response']['params']['flow_token'])->toBe($this->token);

        $user = User::query()->where('phone', '9847000999')->firstOrFail();
        $student = $user->students()->firstOrFail();

        expect($user->name)->toBe('RESHMA')
            ->and($user->phone_verified_at)->not->toBeNull()
            ->and($user->tokens()->count())->toBe(0)
            ->and(subscriptionOf($user)?->isTrialing())->toBeTrue()
            ->and($student->name)->toBe('AMMU')
            ->and($student->school_id)->toBe($this->school->id)
            ->and($student->gender)->toBe('female')
            ->and(User::query()->where('phone', '9847000777')->exists())->toBeFalse();

        // Welcome, with the menu, in the chat.
        expect(isMenu(collect(sent())->last()))->toBeTrue()
            ->and(bodyOf(collect(sent())->slice(-2)->first()))->toContain('Welcome to')->toContain('no password needed');

        // Signed in with WhatsApp: the menu's Log in opens the new account.
        says('919847000999', tap: 'login');
        expect(query(lastLink())['r'] ?? null)->not->toBeNull();

        // Spent: the same form cannot make a second account.
        $again = formScreen(['action' => 'INIT', 'flow_token' => $this->token])->assertOk()->json();
        expect($again['data']['error'])->toContain('expired');
    });

    it('takes a school typed in when it is not in the list', function () {
        step('CHILD', ['parent_name' => 'Reshma', 'student_name' => 'Ammu', 'gender' => 'female', 'grade_id' => (string) $this->grade, 'dob' => '']);
        $where = ['district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $this->school->sub_district_id];

        $missing = step('SCHOOL', [...$where, 'school_id' => 'other', 'school_name_other' => '']);
        expect($missing['screen'])->toBe('SCHOOL')->and($missing['data']['has_error'])->toBeTrue();

        expect(step('SCHOOL', [...$where, 'school_id' => 'other', 'school_name_other' => 'St Marys LP'])['screen'])->toBe('SUCCESS');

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
            ->flow_data_secret->toBe($request['data_secret'])
            // The layout it holds, so answers are shaped to fit it.
            ->register_flow_version->toBe(App\Services\WhatsappAssistant\RegistrationForm::VERSION);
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
        config()->set('quiz.whatsapp_assistant.free_questions_per_day', 5);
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

        // A trial is not paid: the free questions set above, then the summary with
        // one button - Subscribe, signed in on the subscription page.
        $summary = collect(sent())->last();
        expect(bodyOf($summary))->toContain('4 of 5 right')->toContain("today's free questions")
            ->and(isSubscribeLink($summary))->toBeTrue();

        // Asking for more the same day: the same way to subscribe, nothing else.
        says('919847000501', tap: 'quiz');
        expect(bodyOf(collect(sent())->last()))->toContain("today's free questions")
            ->and(isSubscribeLink(collect(sent())->last()))->toBeTrue()
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);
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

    it('gives a family with no plan today\'s daily quiz, once, then the way to subscribe', function () {
        bank();
        subscriptionOf($this->account)->forceFill([
            'status' => App\Enums\SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        says('919847000501', tap: 'quiz');
        expect(bodyOf(collect(sent())->last()))->toContain('Question 1 of 5');

        foreach (range(1, 5) as $i) {
            answerOut();
        }

        // Every answer is a daily-quiz answer - nothing from the feed.
        expect(App\Models\DailyQuizAnswer::query()->count())->toBe(5)
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5)
            ->and(App\Models\UserQuestionState::query()->count())->toBe(0);

        $summary = collect(sent())->last();
        expect(bodyOf($summary))->toContain('5 of 5 right')
            ->and(isSubscribeLink($summary))->toBeTrue();

        // Again the same day: straight to the plans, nothing served.
        says('919847000501', tap: 'quiz');
        expect(isSubscribeLink(collect(sent())->last()))->toBeTrue()
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);
    });

    it('says so when there is nothing left to serve', function () {
        payYearly($this->account);
        says('919847000501', tap: 'quiz');

        expect(collect(sent())->last()['interactive']['body']['text'])->toContain("You've answered everything");
    });
});

describe('the daily quiz', function () {
    beforeEach(fn () => test()->travelTo(now()->setTime(18, 40)));

    /** The menu's rows as id => description. */
    function menuRows(): array
    {
        says('919847000501', 'Hi');

        return collect(collect(sent())->last()['interactive']['action']['sections'][0]['rows'])->pluck('description', 'id')->all();
    }

    function expirePlan(User $account): void
    {
        subscriptionOf($account)->forceFill(['status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDay()])->save();
    }

    it('is all an unpaid child plays, on a trial or with no plan, once a day', function (bool $expired) {
        bank();

        if ($expired) {
            expirePlan($this->account);
        }

        expect(menuRows())->toHaveKey('daily', '5 questions left today - double points')->not->toHaveKey('quiz');

        says('919847000501', tap: 'daily');
        foreach (range(1, 5) as $i) {
            answerOut();
        }

        $done = collect(sent())->last();
        expect(bodyOf($done))->toContain('5 of 5 right')->toContain('opens in *5 hours 20 minutes*')
            ->and(isSubscribeLink($done))->toBeTrue()
            ->and(App\Models\DailyQuizAnswer::query()->count())->toBe(5)
            ->and(App\Models\UserQuestionState::query()->count())->toBe(0);

        // Trying again - from the menu, or an old "Answer questions" row - only
        // says how long is left, worked out afresh.
        test()->travel(5)->hours();

        foreach (['daily', 'quiz'] as $tap) {
            says('919847000501', tap: $tap);
            expect(bodyOf(collect(sent())->last()))->toContain('once a day')->toContain('opens in *20 minutes*')
                ->and(isSubscribeLink(collect(sent())->last()))->toBeTrue();
        }

        expect(App\Models\QuestionResponse::query()->count())->toBe(5)
            ->and(menuRows()['daily'])->toBe('Done today - next in 20 minutes');

        // Midnight in India: a new one.
        test()->travel(30)->minutes();
        expect(menuRows()['daily'])->toContain('5 questions left today');
    })->with(['on a trial' => false, 'with no plan' => true]);

    it('is there for a paid child too, beside the feed', function () {
        payYearly($this->account);
        bank(12);

        expect(menuRows())->toHaveKeys(['daily', 'quiz']);

        says('919847000501', tap: 'daily');
        foreach (range(1, 5) as $i) {
            answerOut();
        }

        $done = collect(sent())->last();
        expect(bodyOf($done))->toContain('5 of 5 right')->toContain('opens in *5 hours 20 minutes*')
            ->and(buttonIds($done))->toBe(['quiz', 'menu'])
            ->and(App\Models\DailyQuizAnswer::query()->count())->toBe(5);

        // The feed is still theirs, and is not the daily quiz.
        says('919847000501', tap: 'quiz');
        answerOut();
        expect(App\Models\DailyQuizAnswer::query()->count())->toBe(5)
            ->and(App\Models\QuestionResponse::query()->count())->toBe(6);
    });

    it('runs in the form, once', function (bool $paid) {
        if ($paid) {
            payYearly($this->account);
        }

        publishQuizForm();
        bank();

        says('919847000501', tap: 'daily');
        $flow = collect(sent())->last()['interactive'];
        expect($flow['type'])->toBe('flow')->and($flow['body']['text'])->toContain('Daily Quiz');

        // A second form, opened only after the first has been played.
        says('919847000501', tap: 'daily');
        $second = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];

        $token = $flow['action']['parameters']['flow_token'];
        $set = quizScreen($token, ['action' => 'INIT']);
        $summary = quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_FIVE', 'data' => collect(range(1, 5))
            ->mapWithKeys(fn ($n) => ["a{$n}" => $set['data']["o{$n}"][0]['id']])->all()]);

        expect($summary['data']['score'])->toBe('5 of 5 right')
            ->and($summary['data']['summary'])->toContain('opens in *5 hours 20 minutes*')
            ->and(App\Models\DailyQuizAnswer::query()->count())->toBe(5)
            ->and(bodyOf(collect(sent())->last()))->toContain('5 of 5 right')->toContain('opens in');

        expect(quizScreen($second, ['action' => 'INIT'])['data']['summary'])->toContain('once a day')
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);

        says('919847000501', tap: 'daily');
        expect(bodyOf(collect(sent())->last()))->toContain('once a day');
    })->with(['on a trial' => false, 'paid' => true]);

    it('sends a child to the app for the questions WhatsApp cannot ask', function () {
        bank(4);
        App\Models\Question::factory()->inGrade(4)->subject('MATHS')->create(['type' => App\Enums\QuestionType::FillBlank]);

        says('919847000501', tap: 'daily');
        foreach (range(1, 4) as $i) {
            answerOut();
        }

        // One tap to the rest of the same set, signed in.
        expect(bodyOf(collect(sent())->last()))->toContain('One question of today')->toContain('in the app')
            ->and(query(lastLink())['next'])->toBe('/app/play?daily=1')
            ->and(menuRows()['daily'])->toBe('1 left today, in the app');
    });
});

it('carries one daily quiz between the app and WhatsApp', function () {
    bank();
    $token = test()->postJson('/api/v1/auth/login', ['login' => '9847000501', 'password' => 'secret123', 'device_name' => 'app'])->json('data.token');
    $set = fn () => test()->withToken($token)->getJson('/api/v1/daily-quiz')->assertOk()->json('data');
    $asked = collect($set()['questions'])->pluck('id');
    $answerInApp = function (int $id) use ($token): void {
        $option = App\Models\Question::query()->findOrFail($id)->options()->where('is_correct', true)->value('id');
        test()->withToken($token)->postJson('/api/v1/daily-quiz/answers', ['question_id' => $id, 'answer' => ['option_id' => $option]])->assertSuccessful();
    };

    // Two in the app, two here, and the last one back in the app.
    $answerInApp($asked[0]);
    $answerInApp($asked[1]);

    says('919847000501', tap: 'daily');
    expect(WhatsappChat::query()->where('phone', '9847000501')->first()->state['quiz']['current'])->toBe($asked[2]);
    answerOut();
    answerOut();
    $answerInApp($asked[4]);

    expect(App\Models\DailyQuizAnswer::query()->pluck('question_id')->sort()->values()->all())->toBe($asked->sort()->values()->all());

    says('919847000501', tap: 'daily');
    expect(bodyOf(collect(sent())->last()))->toContain('once a day');
});

describe('a sign-up left unfinished', function () {
    beforeEach(function () {
        AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'whatsapp');
        $this->signUp = fn (): array => test()->postJson('/api/v1/auth/register/start', [
            'name' => 'Meera', 'student_name' => 'Anu', 'phone' => '9847000999', ...registrationFields(),
            'password' => 'typed-on-web', 'password_confirmation' => 'typed-on-web',
            'grade_id' => Grade::query()->where('number', 4)->value('id'),
        ])->assertCreated()->json('data');
    });

    it('is finished in the chat with one tap, without the password typed on the website', function () {
        ($this->signUp)();

        says('919847000999', 'hi');
        $offer = collect(sent())->last();
        expect(bodyOf($offer))->toContain('Meera')->toContain('Anu')->toContain('Class 4')
            ->and(buttonIds($offer))->toBe(['reg:resume', 'reg:restart', 'demo']);

        says('919847000999', tap: 'reg:resume');

        $user = User::query()->where('phone', '9847000999')->firstOrFail();
        expect($user->name)->toBe('MEERA')
            ->and($user->phone_verified_at)->not->toBeNull()
            ->and($user->students()->first())->name->toBe('ANU')->school_id->not->toBeNull()
            ->and(Illuminate\Support\Facades\Hash::check('typed-on-web', $user->password))->toBeFalse()
            ->and(App\Models\PendingRegistration::query()->first()->details)->toBeNull()
            ->and(isMenu(collect(sent())->last()))->toBeTrue();
    });

    it('is offered only to its own number, and can be started again', function () {
        ($this->signUp)();

        says('919847000998', 'hi');
        expect(buttonIds(collect(sent())->last()))->toBe(['demo', 'register']);
        says('919847000998', tap: 'reg:resume');
        expect(User::query()->where('phone', '9847000998')->exists())->toBeFalse();

        says('919847000999', tap: 'register');
        expect(buttonIds(collect(sent())->last()))->toContain('reg:resume');
        says('919847000999', tap: 'reg:restart');
        expect(bodyOf(collect(sent())->last()))->toContain("parent's name");
    });

    it('carries on in the chat from the question it stopped at', function () {
        says('919847000999', tap: 'register');
        says('919847000999', 'Reshma');
        says('919847000999', 'hi');
        expect(buttonIds(collect(sent())->last()))->toBe(['reg:continue', 'reg:restart', 'demo']);

        says('919847000999', tap: 'reg:continue');
        expect(bodyOf(collect(sent())->last()))->toContain("child's name");
    });

    it('keeps the child\'s details when the form is opened again', function () {
        publishForm();
        $token = fn () => collect(sent())->last()['interactive']['action']['parameters']['flow_token'];

        says('919847000999', tap: 'register');
        formScreen(['action' => 'data_exchange', 'screen' => 'CHILD', 'flow_token' => $token(), 'data' => [
            'parent_name' => 'Reshma', 'student_name' => 'Anu', 'gender' => 'female', 'dob' => '',
            'grade_id' => (string) Grade::query()->where('number', 4)->value('id'),
        ]])->assertOk();

        says('919847000999', tap: 'register');
        expect(formScreen(['action' => 'INIT', 'flow_token' => $token()])->json('data'))
            ->parent_name->toBe('Reshma')->student_name->toBe('Anu');
    });

    it('offers the chat under the Open app button when the website\'s message finishes it', function () {
        says('919847000999', ($this->signUp)()['whatsapp']['text']);

        [$welcome, $menu] = collect(sent())->slice(-2)->values()->all();
        expect($welcome['interactive']['action']['parameters']['display_text'])->toBe('Open app')
            ->and(isMenu($menu))->toBeTrue()
            ->and(bodyOf($menu))->toContain('carry on right here')
            ->and(User::query()->where('phone', '9847000999')->exists())->toBeTrue();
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
        config()->set('quiz.whatsapp_assistant.free_questions_per_day', 5);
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
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);

        // Each question reviewed: number and result, the question, your answer,
        // and the correct answer - or that yours was it.
        $third = App\Models\Question::query()->with('options')->findOrFail(App\Models\QuestionResponse::query()->orderBy('id')->skip(2)->value('question_id'));
        expect($summary['data']['r3'])->toBeTrue()
            ->and($summary['data']['r3_head'])->toBe('Question 3 - ❌ Wrong')
            ->and($summary['data']['r3_question'])->toBe($third->body)
            ->and($summary['data']['r3_yours'])->toBe('Your answer: B) '.$third->options[1]->body)
            ->and($summary['data']['r3_answer'])->toBe('Correct answer: A) '.$third->options[0]->body)
            ->and($summary['data']['r1_head'])->toStartWith('Question 1 - ✅ Correct +')
            ->and($summary['data']['r1_answer'])->toBe('✅ That is the correct answer.');

        // And the same review in the chat, before the summary and its buttons.
        $review = bodyOf(collect(sent())->slice(-2)->first());
        expect($review)->toContain('*Your answers*')->toContain('*Question 3 - ❌ Wrong*')->toContain('Correct answer: A) ');

        // A trial's five free questions are used up: Subscribe, not another set.
        expect(isSubscribeLink(collect(sent())->last()))->toBeTrue();

        // Finished: the same form counts for nothing more - and the chat gets
        // the menu to carry on with, once, however often the old form is opened.
        $before = count(sent());
        expect(quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_FIVE', 'data' => $answers])['data']['summary'])
            ->toContain('expired')
            ->and(App\Models\QuestionResponse::query()->count())->toBe(5);
        quizScreen($token, ['action' => 'INIT']);

        $after = array_slice(sent(), $before);
        expect($after)->toHaveCount(1)
            ->and($after[0]['interactive']['type'])->toBe('list')
            ->and($after[0]['interactive']['action']['button'])->toBe('☰ Menu');
    });

    it('puts a long option on its own line in the review', function () {
        expect(App\Services\WhatsappAssistant\AssistantMessages::labelled('Your answer', 'B) 56'))->toBe('Your answer: B) 56')
            ->and(App\Services\WhatsappAssistant\AssistantMessages::labelled('Your answer', 'B) The water evaporates and falls as rain'))
            ->toBe("Your answer:\nB) The water evaporates and falls as rain");
    });

    it('hides the review slots a short set does not use', function () {
        config()->set('quiz.whatsapp_assistant.free_questions_per_day', 5);
        publishQuizForm();
        bank();

        foreach (range(1, 3) as $i) {
            App\Services\WhatsappAssistant\QuizQuestions::spendFree($this->account->defaultStudent());
        }

        says('919847000501', tap: 'quiz');
        $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];
        $set = quizScreen($token, ['action' => 'INIT']);
        $summary = quizScreen($token, ['action' => 'data_exchange', 'screen' => 'QUESTION_TWO', 'data' => [
            'a1' => $set['data']['o1'][0]['id'], 'a2' => $set['data']['o2'][0]['id'],
        ]]);

        expect($summary['data']['r2'])->toBeTrue()
            ->and($summary['data']['r3'])->toBeFalse()
            ->and($summary['data']['r5_head'])->toBe('');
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
        config()->set('quiz.whatsapp_assistant.free_questions_per_day', 5);
        publishQuizForm();
        bank();

        // Three answered on WhatsApp already today: two free questions left.
        foreach (range(1, 3) as $i) {
            App\Services\WhatsappAssistant\QuizQuestions::spendFree($this->account->defaultStudent());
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
            ->and(collect(collect(sent())->last()['interactive']['action']['buttons'])->pluck('reply.id')->all())->toBe(['register']);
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

describe('choosing the exam at sign-up', function () {
    // With LSS alone open the existing sign-up tests cover it: no exam question.
    // Here USS and PSC (no classes) are opened too.
    beforeEach(function () {
        App\Models\ExamCategory::query()->whereIn('code', ['USS', 'PSC'])->update(['is_active' => true, 'is_published' => true]);

        $this->exam = fn (string $code): int => (int) App\Models\ExamCategory::query()->where('code', $code)->value('id');
        $this->school = App\Models\School::factory()->create(['name_en' => 'GUPS KOTTOOLI']);
    });

    /** The chat's sign-up up to the exam question. */
    function upToTheExam(): void
    {
        says('919847000999', tap: 'register');
        says('919847000999', 'Reshma');
        says('919847000999', 'Ammu');
        says('919847000999', tap: 'reg:gender:female');
        says('919847000999', tap: 'reg:dob:skip');
    }

    function chooseSchool(App\Models\School $school): void
    {
        says('919847000999', tap: "reg:district:{$school->district_id}");
        says('919847000999', tap: "reg:sub:{$school->sub_district_id}");
        says('919847000999', 'kottooli');
        says('919847000999', tap: "reg:school:{$school->id}");
    }

    it('asks the exam in the chat, then only that exam\'s classes', function () {
        upToTheExam();

        $ask = collect(sent())->last();
        expect(bodyOf($ask))->toContain('exam')
            ->and(buttonIds($ask))->toBe(['reg:category:'.($this->exam)('LSS'), 'reg:category:'.($this->exam)('USS'), 'reg:category:'.($this->exam)('PSC')]);

        says('919847000999', tap: 'reg:category:'.($this->exam)('USS'));

        $classes = collect(collect(sent())->last()['interactive']['action']['sections'][0]['rows'])->pluck('title')->all();
        expect($classes)->toBe(['Class 5', 'Class 6', 'Class 7']);

        // A class of another exam is refused.
        says('919847000999', tap: 'reg:grade:'.Grade::query()->where('number', 4)->value('id'));
        expect(bodyOf(collect(sent())->slice(-2)->first()))->toBe('Choose a class from the list.');

        says('919847000999', tap: 'reg:grade:'.Grade::query()->where('number', 6)->value('id'));
        chooseSchool($this->school);

        $student = User::query()->where('phone', '9847000999')->firstOrFail()->students()->firstOrFail();
        expect($student->exam_category_id)->toBe(($this->exam)('USS'))
            ->and($student->exam_category_locked)->toBeTrue();
    });

    it('skips the class in the chat for an exam without classes', function () {
        upToTheExam();
        says('919847000999', tap: 'reg:category:'.($this->exam)('PSC'));

        // Straight on to the district.
        expect(collect(collect(sent())->last()['interactive']['action']['sections'][0]['rows'])->pluck('id'))
            ->toContain("reg:district:{$this->school->district_id}");

        chooseSchool($this->school);

        $student = User::query()->where('phone', '9847000999')->firstOrFail()->students()->firstOrFail();
        expect($student->exam_category_id)->toBe(($this->exam)('PSC'))
            ->and($student->grade_id)->toBeNull();
    });

    it('asks the exam on the form, then fills in its classes', function () {
        publishForm();
        says('919847000999', tap: 'register');
        $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];
        $step = fn (array $data) => formScreen(['action' => 'data_exchange', 'screen' => 'CHILD', 'data' => $data, 'flow_token' => $token])->assertOk()->json();

        $init = formScreen(['action' => 'INIT', 'flow_token' => $token])->assertOk()->json('data');

        // Exactly the data the form declares - Meta refuses an answer that does not fit.
        $declared = collect(App\Services\WhatsappAssistant\RegistrationForm::definition()['screens'])->firstWhere('id', 'CHILD')['data'];
        expect(array_keys($init))->toEqualCanonicalizing(array_keys($declared));

        expect($init['has_categories'])->toBeTrue()
            ->and(collect($init['categories'])->pluck('title')->all())->toBe(['LSS', 'USS', 'PSC'])
            ->and($init['has_grades'])->toBeFalse();

        // Choosing LSS lists LSS's classes, and keeps the names typed so far.
        $lss = $step(['trigger' => 'category', 'exam_category_id' => (string) ($this->exam)('LSS'), 'parent_name' => 'Reshma', 'student_name' => 'Ammu'])['data'];
        expect($lss['has_grades'])->toBeTrue()
            ->and(collect($lss['grades'])->pluck('title')->all())->toBe(['Class 1', 'Class 2', 'Class 3', 'Class 4'])
            ->and($lss['parent_name'])->toBe('Reshma');

        $child = ['parent_name' => 'Reshma', 'student_name' => 'Ammu', 'gender' => 'female', 'dob' => ''];

        // No exam chosen: asked for one.
        expect($step([...$child, 'exam_category_id' => '0', 'grade_id' => '0'])['data']['error'])->toBe('Choose an exam from the list.');

        // An exam with classes needs one.
        expect($step([...$child, 'exam_category_id' => (string) ($this->exam)('LSS'), 'grade_id' => '0'])['data']['has_error'])->toBeTrue();

        // PSC has none: no class list, and Next goes on without one.
        $psc = $step(['trigger' => 'category', 'exam_category_id' => (string) ($this->exam)('PSC')])['data'];
        expect($psc['has_grades'])->toBeFalse();

        expect($step([...$child, 'exam_category_id' => (string) ($this->exam)('PSC'), 'grade_id' => '0'])['screen'])->toBe('SCHOOL');

        formScreen(['action' => 'data_exchange', 'screen' => 'SCHOOL', 'flow_token' => $token, 'data' => [
            'district_id' => (string) $this->school->district_id, 'sub_district_id' => (string) $this->school->sub_district_id,
            'school_id' => (string) $this->school->id, 'school_name_other' => '',
        ]])->assertOk();

        $student = User::query()->where('phone', '9847000999')->firstOrFail()->students()->firstOrFail();
        expect($student->exam_category_id)->toBe(($this->exam)('PSC'))
            ->and($student->grade_id)->toBeNull();
    });
});

it('asks no exam when only one is open, and lets the class decide it', function () {
    publishForm();
    says('919847000999', tap: 'register');
    $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];

    $init = formScreen(['action' => 'INIT', 'flow_token' => $token])->assertOk()->json('data');

    expect($init['has_categories'])->toBeFalse()
        ->and($init['has_grades'])->toBeTrue();
});

it('keeps answering a form set up before the exam question in its first shape', function () {
    publishForm(version: null);
    says('919847000999', tap: 'register');
    $token = collect(sent())->last()['interactive']['action']['parameters']['flow_token'];

    $init = formScreen(['action' => 'INIT', 'flow_token' => $token])->assertOk()->json('data');

    expect($init)->not->toHaveKey('has_categories')
        ->and(collect($init['grades'])->pluck('title'))->toContain('Class 4');
});

it('signs up in the chat while the form at Meta cannot ask the exam', function () {
    App\Models\ExamCategory::query()->where('code', 'USS')->update(['is_published' => true]);
    publishForm(version: null);

    says('919847000999', tap: 'register');

    // The chat's first question, not the form.
    expect(bodyOf(collect(sent())->last()))->toContain("parent's name");
});

describe('a family with more than one child', function () {
    beforeEach(function () {
        // Ammu (class 4, LSS) registered in the outer beforeEach; Kiran is a
        // class-6 sibling with a trial of his own, in his own category.
        $this->ammu = $this->account->defaultStudent();
        $this->kiran = App\Models\Student::factory()->forAccount($this->account)->inGrade(6)
            ->create(['name' => 'KIRAN']);
        app(App\Actions\StartTrial::class)->forStudent($this->kiran);
    });

    /** @return list<string> the ids of a list message's rows */
    function rowIds(array $message): array
    {
        return collect($message['interactive']['action']['sections'][0]['rows'])->pluck('id')->all();
    }

    it('offers Switch child in the menu, playing as the default child', function () {
        says('919847000501', 'Hi');

        $menu = sent()[0];

        expect(rowIds($menu))->toContain('switch')
            ->and(bodyOf($menu))->toContain('Hi Ammu!');
    });

    it('lists every child with the plan each is on, and switches to the one tapped', function () {
        says('919847000501', tap: 'switch');

        $list = collect(sent())->last();

        expect(rowIds($list))->toBe(['switch:'.$this->ammu->id, 'switch:'.$this->kiran->id])
            ->and(json_encode($list['interactive']['action']['sections'][0]['rows'], JSON_UNESCAPED_UNICODE))
            ->toContain('Free trial until');

        says('919847000501', tap: 'switch:'.$this->kiran->id);

        $menu = collect(sent())->last();

        expect(isMenu($menu))->toBeTrue()
            ->and(bodyOf($menu))->toContain('Now playing as *Kiran*')
            ->and(WhatsappChat::query()->where('phone', '9847000501')->value('student_id'))->toBe($this->kiran->id);

        // And it stays: the next greeting is Kiran's.
        says('919847000501', 'Hi');
        expect(bodyOf(collect(sent())->last()))->toContain('Hi Kiran!');
    });

    it('refuses to switch to a child on another account', function () {
        $stranger = makeStudent(4);

        says('919847000501', tap: 'switch:'.$stranger->id);

        expect(WhatsappChat::query()->where('phone', '9847000501')->value('student_id'))->toBeNull()
            ->and(bodyOf(collect(sent())->last()))->toContain('Hi Ammu!');
    });

    it('opens the plans on the chosen child, whose own plan decides', function () {
        // Kiran's trial has ended; Ammu's has not.
        subscriptionOf($this->kiran)->forceFill(['status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDay()])->save();

        says('919847000501', tap: 'switch:'.$this->kiran->id);
        expect(bodyOf(collect(sent())->last()))->toContain('No plan - Daily Quiz only');

        says('919847000501', tap: 'subscribe');
        expect(query(lastLink())['next'])->toBe('/app/subscription?student='.$this->kiran->id);

        // Back to Ammu: still on her trial.
        says('919847000501', tap: 'switch:'.$this->ammu->id);
        expect(bodyOf(collect(sent())->last()))->toContain('Free trial until');
    });
});
