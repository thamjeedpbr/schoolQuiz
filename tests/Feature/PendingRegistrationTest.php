<?php

declare(strict_types=1);

use App\Facades\WhatsApp;
use App\Models\Grade;
use App\Models\PendingRegistration;
use App\Models\PhoneVerification;
use App\Models\QuikpairConnection;
use App\Models\User;
use App\Services\WhatsApp\WhatsAppResponse;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config([
        'whatsapp.enabled' => true,
        'quiz.whatsapp_assistant.site_url' => 'https://hywill.test',
        'quiz.phone_verification.open_app_url' => 'https://hywill.test/app',
    ]);

    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'whatsapp');

    QuikpairConnection::query()->create([
        'api_key' => 'qp_live_test',
        'base_url' => 'https://qp.test/api/v1/whatsapp',
        'display_phone_number' => '+91 90000 00000',
        'webhook_secret' => 'whsec_test',
    ]);

    Http::fake(fn () => Http::response(['id' => 'msg_out', 'status' => 'queued'], 202));
});

function signUpForm(array $extra = []): array
{
    return [
        'name' => 'Meera', 'student_name' => 'Ammu', 'phone' => '9847022222',
        'password' => 'secret123', 'password_confirmation' => 'secret123',
        'grade_id' => Grade::query()->where('number', 4)->value('id'),
        ...registrationFields(),
        ...$extra,
    ];
}

/** @return array<string, mixed> */
function startSignUp(array $extra = []): array
{
    return test()->postJson('/api/v1/auth/register/start', signUpForm($extra))->assertCreated()->json('data');
}

function messageUs(string $text, string $from = '919847022222'): void
{
    $body = json_encode(['id' => 'evt_1', 'event' => 'message.received', 'data' => ['message' => [
        'direction' => 'in', 'from' => $from, 'type' => 'text', 'text' => ['body' => $text],
    ]]]);
    $t = time();

    test()->call('POST', '/api/v1/webhooks/quikpair', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'whsec_test'),
    ], $body)->assertOk();
}

/** @return list<array<string, mixed>> */
function repliesSent(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn ($r): bool => str_ends_with($r->url(), '/messages'))
        ->map(fn ($r): array => $r->data())->values()->all();
}

function openAppReference(): string
{
    parse_str((string) parse_url(collect(repliesSent())->last()['interactive']['action']['parameters']['url'], PHP_URL_QUERY), $query);

    return (string) $query['r'];
}

it('saves the form, encrypted, and makes no account yet', function () {
    $data = startSignUp();

    expect($data['registration_id'])->toMatch('/^HW\d{8}$/')
        ->and($data['whatsapp']['text'])->toContain('REGISTER ')->toContain($data['registration_id'])
        ->and(User::query()->where('phone', '9847022222')->exists())->toBeFalse();

    $pending = PendingRegistration::query()->sole();

    expect((string) DB::table('pending_registrations')->value('details'))->not->toContain('AMMU')
        ->and($pending->details['student_name'])->toBe('AMMU')
        ->and(Hash::check('secret123', $pending->details['password']))->toBeTrue()
        ->and($pending->details)->not->toHaveKey('password_confirmation');
});

it('creates the account from the message alone and welcomes the family by name', function () {
    $data = startSignUp();

    messageUs($data['whatsapp']['text']);

    $user = User::query()->where('phone', '9847022222')->sole();
    $reply = collect(repliesSent())->sole()['interactive'];

    expect($user->phone_verified_at)->not->toBeNull()
        ->and($user->tokens()->count())->toBe(0)
        ->and($user->defaultStudent()?->name)->toBe('AMMU')
        ->and($reply['body']['text'])->toContain('Welcome')->toContain('Meera')->toContain('Ammu')
        ->and($reply['footer']['text'])->toBe('Works once, for 1 hour')
        ->and($reply['action']['parameters']['display_text'])->toBe('Open app')
        ->and($reply['action']['parameters']['url'])->toStartWith('https://hywill.test/auth/whatsapp?r=')
        ->and(PendingRegistration::query()->sole()->details)->toBeNull();

    // The chosen password works too.
    $this->postJson('/api/v1/auth/login', ['login' => '9847022222', 'password' => 'secret123'])->assertOk();
});

it('signs in from the Open app button once', function () {
    messageUs(startSignUp()['whatsapp']['text']);
    $r = openAppReference();

    $this->travel(59)->minutes();
    $this->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertOk()->assertJsonPath('data.student.name', 'AMMU');
    $this->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertStatus(422);
});

it('refuses the Open app button after an hour', function () {
    messageUs(startSignUp()['whatsapp']['text']);
    $r = openAppReference();

    $this->travel(61)->minutes();
    $this->postJson('/api/v1/auth/phone/login', ['reference' => $r])->assertStatus(422);
});

it('signs in the page that was waiting, once, without a second account', function () {
    $data = startSignUp();
    $finish = fn () => $this->postJson('/api/v1/auth/register/finish', ['reference' => $data['reference']]);

    $finish()->assertStatus(422)->assertJsonPath('error_code', 'PHONE_NOT_VERIFIED');
    messageUs($data['whatsapp']['text']);

    $finish()->assertCreated()->assertJsonStructure(['data' => ['token', 'user', 'student']]);
    $finish()->assertStatus(422);

    expect(User::query()->where('phone', '9847022222')->count())->toBe(1);
});

it('needs the right code, registration ID and phone together', function () {
    $data = startSignUp();
    $text = $data['whatsapp']['text'];

    messageUs($text, '919847077777');
    messageUs(str_replace($data['registration_id'], 'HW00000000', $text));
    messageUs(str_replace($data['registration_id'], '', $text));
    messageUs((string) preg_replace('/REGISTER \w+/', 'REGISTER AAAAAAAAAA', $text));

    expect(User::query()->where('phone', '9847022222')->exists())->toBeFalse();

    messageUs($text);

    expect(User::query()->where('phone', '9847022222')->exists())->toBeTrue();
});

it('keeps only the latest try, and makes the family wait between tries', function () {
    $first = startSignUp();
    $this->postJson('/api/v1/auth/register/start', signUpForm())->assertStatus(429);

    $this->travel(61)->seconds();
    $second = startSignUp(['student_name' => 'Appu']);

    messageUs($first['whatsapp']['text']);
    expect(User::query()->where('phone', '9847022222')->exists())->toBeFalse();

    messageUs($second['whatsapp']['text']);
    expect(User::query()->where('phone', '9847022222')->sole()->defaultStudent()?->name)->toBe('APPU');
});

it('checks the whole form before saving, and refuses a registered number', function () {
    $this->postJson('/api/v1/auth/register/start', signUpForm(['student_name' => '']))->assertStatus(422);
    makeStudent(4)->account->forceFill(['phone' => '9847022222'])->save();
    $this->postJson('/api/v1/auth/register/start', signUpForm())->assertStatus(422);

    expect(PendingRegistration::query()->count())->toBe(0);
});

it('never opens an account that appeared meanwhile to the waiting page', function () {
    $data = startSignUp();
    makeStudent(4)->account->forceFill(['phone' => '9847022222'])->save();

    messageUs($data['whatsapp']['text']);

    $this->postJson('/api/v1/auth/register/finish', ['reference' => $data['reference']])
        ->assertStatus(422)->assertJsonPath('error_code', 'PHONE_TAKEN');
});

it('is refused while verification is off', function () {
    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'off');

    $this->postJson('/api/v1/auth/register/start', signUpForm())
        ->assertStatus(409)->assertJsonPath('error_code', 'PHONE_VERIFICATION_DISABLED');
});

it('finishes a sign-up proven by a typed code', function () {
    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'otp');
    $text = '';
    WhatsApp::shouldReceive('supports')->andReturn(false);
    WhatsApp::shouldReceive('sendText')->andReturnUsing(function (string $to, string $sent) use (&$text) {
        $text = $sent;

        return new WhatsAppResponse('log', waMessageId: 'wamid.T', to: $to);
    });

    $data = startSignUp();
    preg_match('/\*(\d{6})\*/', $text, $m);

    $this->postJson('/api/v1/auth/phone/verify', ['reference' => $data['reference'], 'code' => $m[1]])->assertOk();
    $this->postJson('/api/v1/auth/register/finish', ['reference' => $data['reference']])->assertCreated();
});

it('does not make a new family wait to log in because of the welcome link', function () {
    messageUs(startSignUp()['whatsapp']['text']);

    $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'login'])->assertCreated();
});

it('forgets saved sign-ups after a day', function () {
    startSignUp();
    $this->travel(25)->hours();

    $this->artisan('model:prune', ['--model' => [PendingRegistration::class]])->assertSuccessful();

    expect(PendingRegistration::query()->count())->toBe(0)
        ->and(PhoneVerification::query()->count())->toBe(1);
});

describe('checking the number first', function () {
    it('says whether a number is registered', function () {
        makeStudent(4)->account->forceFill(['phone' => '9847011111'])->save();

        $this->postJson('/api/v1/auth/register/check', ['phone' => '+91 98470 11111'])->assertOk()->assertJsonPath('data.status', 'registered');
        $this->postJson('/api/v1/auth/register/check', ['phone' => '9847022222'])->assertOk()->assertJsonPath('data.status', 'new');
        $this->postJson('/api/v1/auth/register/check', ['phone' => '12345'])->assertStatus(422);
    });

    it('gives the saved form back to the device that started it, without the password', function () {
        $data = startSignUp();

        $details = $this->postJson('/api/v1/auth/register/check', ['phone' => '9847022222', 'reference' => $data['reference']])
            ->assertOk()->assertJsonPath('data.status', 'pending')->json('data.details');

        expect($details)->toMatchArray(['name' => 'MEERA', 'student_name' => 'AMMU', 'gender' => 'female'])
            ->and($details['school_id'])->not->toBeNull()
            ->and($details)->not->toHaveKeys(['password', 'phone']);
    });

    it('never shows a saved sign-up to anybody else', function () {
        $mine = startSignUp();
        $other = startSignUp(['phone' => '9847033333', 'student_name' => 'Appu']);

        foreach ([null, 'made-up', $other['reference']] as $reference) {
            $this->postJson('/api/v1/auth/register/check', ['phone' => '9847022222', 'reference' => $reference])
                ->assertOk()->assertJsonPath('data.status', 'new')->assertJsonPath('data.details', null);
        }

        expect($mine['reference'])->not->toBe($other['reference']);
    });

    it('says registered once the sign-up is finished', function () {
        $data = startSignUp();
        messageUs($data['whatsapp']['text']);

        $this->postJson('/api/v1/auth/register/check', ['phone' => '9847022222', 'reference' => $data['reference']])
            ->assertJsonPath('data.status', 'registered')->assertJsonPath('data.details', null);
    });
});
