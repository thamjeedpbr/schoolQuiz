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
            ->and($rows)->toBe(['subscribe', 'login', 'reset']);

        expect(WhatsappChat::query()->where('phone', '9847000501')->first())
            ->user_id->toBe($this->account->id)
            ->windowOpen()->toBeTrue();
    });

    it('sends a number with no account to sign-up, and mints nothing', function () {
        says('919847000999', 'hello');

        expect(lastLink())->toBe('https://hywill.test/auth/register')
            ->and(collect(sent())->last()['interactive']['body']['text'])->toContain("isn't registered")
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
            ->and(lastLink())->toBe('https://hywill.test/auth/register');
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
