<?php

declare(strict_types=1);

use App\Facades\WhatsApp;
use App\Models\Grade;
use App\Models\PhoneVerification;
use App\Models\QuikpairConnection;
use App\Models\User;
use App\Services\WhatsApp\WhatsAppResponse;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config([
        'whatsapp.inbound.secret' => 'whsec_test',
        'whatsapp.inbound.number' => '919000000000',
        'whatsapp.inbound.phone_number_id' => null,
        // Nothing here reaches a real WhatsApp provider; tests that look at
        // what was sent connect a faked QuikPair themselves.
        'whatsapp.enabled' => false,
    ]);

    $this->classFour = Grade::query()->where('number', 4)->value('id');
    $this->texts = collect();
});

function useMethod(string $method): void
{
    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, $method);
}

function captureOtp(): void
{
    WhatsApp::shouldReceive('supports')->andReturn(false);
    WhatsApp::shouldReceive('sendText')->andReturnUsing(function (string $to, string $text) {
        test()->texts->push($text);

        return new WhatsAppResponse('log', waMessageId: 'wamid.T', to: $to);
    });
}

function sentOtp(): string
{
    preg_match('/\*(\d{6})\*/', (string) test()->texts->last(), $m);

    return $m[1] ?? '';
}

/** Post a signed Quikpair `message.received` the way Quikpair would. */
function inbound(string $from, string $text, ?string $secret = 'whsec_test', ?int $at = null, string $event = 'message.received')
{
    $body = json_encode([
        'id' => 'evt_1', 'event' => $event,
        'data' => ['message' => ['direction' => 'in', 'from' => $from, 'type' => 'text', 'text' => ['body' => $text]]],
    ]);
    $t = $at ?? time();
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($secret !== null) {
        $server['HTTP_X_QUIKPAIR_SIGNATURE'] = "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, $secret);
    }

    return test()->call('POST', '/api/v1/webhooks/quikpair', [], [], [], $server, $body);
}

function registerPayload(array $extra = []): array
{
    return array_merge([
        'name' => 'Meera', 'student_name' => 'Meera', 'phone' => '9847022222',
        'password' => 'secret123', 'password_confirmation' => 'secret123',
        'grade_id' => test()->classFour,
        ...registrationFields(),
    ], $extra);
}

describe('method setting', function () {
    it('defaults to off and reports the chosen method', function () {
        $this->getJson('/api/v1/auth/phone-method')->assertOk()->assertJsonPath('data.method', 'off');

        useMethod('whatsapp');

        $this->getJson('/api/v1/auth/phone-method')->assertJsonPath('data.method', 'whatsapp');
    });

    it('refuses to start a verification while off, and registration needs no proof', function () {
        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
            ->assertStatus(409)->assertJsonPath('error_code', 'PHONE_VERIFICATION_DISABLED');

        $this->postJson('/api/v1/auth/register', registerPayload())->assertCreated();
    });
});

describe('OTP method', function () {
    beforeEach(fn () => useMethod('otp'));

    it('registers a phone after the typed code is accepted', function () {
        captureOtp();

        $ref = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
            ->assertCreated()->json('data.reference');

        $this->postJson('/api/v1/auth/register', registerPayload())->assertStatus(422); // no proof yet
        $this->postJson('/api/v1/auth/register', registerPayload(['phone_verification' => $ref]))
            ->assertStatus(422)->assertJsonPath('error_code', 'PHONE_NOT_VERIFIED');

        $this->postJson('/api/v1/auth/phone/verify', ['reference' => $ref, 'code' => sentOtp()])->assertOk();

        $this->postJson('/api/v1/auth/register', registerPayload(['phone_verification' => $ref]))->assertCreated();

        expect(User::where('phone', '9847022222')->first()->phone_verified_at)->not->toBeNull();
    });

    it('spends a proof once', function () {
        captureOtp();
        $ref = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data.reference');
        $this->postJson('/api/v1/auth/phone/verify', ['reference' => $ref, 'code' => sentOtp()]);
        $this->postJson('/api/v1/auth/register', registerPayload(['phone_verification' => $ref]))->assertCreated();

        $this->postJson('/api/v1/auth/register', registerPayload([
            'phone' => '9847033333', 'phone_verification' => $ref,
        ]))->assertStatus(422);
    });

    it('will not accept a proof for a different number', function () {
        captureOtp();
        $ref = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data.reference');
        $this->postJson('/api/v1/auth/phone/verify', ['reference' => $ref, 'code' => sentOtp()]);

        $this->postJson('/api/v1/auth/register', registerPayload(['phone' => '9847033333', 'phone_verification' => $ref]))
            ->assertStatus(422)->assertJsonPath('error_code', 'PHONE_NOT_VERIFIED');
    });

    it('burns the code after too many wrong guesses', function () {
        captureOtp();
        $ref = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data.reference');
        $real = sentOtp();
        $wrong = $real === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/phone/verify', ['reference' => $ref, 'code' => $wrong])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/phone/verify', ['reference' => $ref, 'code' => $real])->assertStatus(422);
    });

    it('stores the code hashed', function () {
        captureOtp();
        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register']);

        $row = PhoneVerification::query()->firstOrFail();
        expect(Hash::check(sentOtp(), $row->getRawOriginal('otp_hash')))->toBeTrue();
    });

    it('signs an existing account in with a verified phone, no password', function () {
        captureOtp();
        $student = makeStudent(4);
        $student->account->forceFill(['phone' => '9847011111'])->save();

        $ref = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847011111', 'purpose' => 'login'])->json('data.reference');
        $this->postJson('/api/v1/auth/phone/verify', ['reference' => $ref, 'code' => sentOtp()])->assertOk();

        $this->postJson('/api/v1/auth/phone/login', ['reference' => $ref])
            ->assertOk()->assertJsonStructure(['data' => ['token', 'user', 'student']]);

        $this->postJson('/api/v1/auth/phone/login', ['reference' => $ref])->assertStatus(422);
    });

    it('says not registered for an unknown number on login, and taken on register', function () {
        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847099999', 'purpose' => 'login'])
            ->assertStatus(404)->assertJsonPath('error_code', 'NOT_REGISTERED');

        $student = makeStudent(4);
        $student->account->forceFill(['phone' => '9847011111'])->save();

        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847011111', 'purpose' => 'register'])
            ->assertStatus(422)->assertJsonPath('error_code', 'PHONE_TAKEN');
    });

    it('enforces the resend cooldown', function () {
        captureOtp();
        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->assertCreated();
        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
            ->assertStatus(429)->assertJsonPath('error_code', 'VERIFICATION_RATE_LIMITED');
    });
});

describe('WhatsApp method', function () {
    beforeEach(fn () => useMethod('whatsapp'));

    it('hands back a wa.me link and sends nothing itself', function () {
        WhatsApp::shouldReceive('sendText')->never();

        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
            ->assertCreated()->assertJsonPath('data.whatsapp.number', '919000000000');

        expect($r->json('data.whatsapp.url'))->toStartWith('https://wa.me/919000000000?text=VERIFY%20')
            ->and($r->json('data.whatsapp.text'))->toStartWith('VERIFY ');
    });

    it('registers once the signed webhook reports the matching sender', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');
        $ref = $r['reference'];

        $this->getJson("/api/v1/auth/phone/{$ref}")->assertJsonPath('data.status', 'pending');
        $this->postJson('/api/v1/auth/register', registerPayload(['phone_verification' => $ref]))->assertStatus(422);

        inbound('919847022222', $r['whatsapp']['text'])->assertOk();

        $this->getJson("/api/v1/auth/phone/{$ref}")->assertJsonPath('data.status', 'verified');
        $this->postJson('/api/v1/auth/register', registerPayload(['phone_verification' => $ref]))->assertCreated();
        $this->getJson("/api/v1/auth/phone/{$ref}")->assertJsonPath('data.status', 'used');
    });

    it('ignores the right code from the wrong phone', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');

        inbound('919847077777', $r['whatsapp']['text'])->assertOk();

        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'pending');
    });

    it('ignores a made-up code and unrelated chat', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');

        inbound('919847022222', 'VERIFY AAAAAAAAAA')->assertOk();
        inbound('919847022222', 'hello there')->assertOk();

        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'pending');
    });

    it('refuses unsigned, wrongly signed and stale webhooks, and everything with no secret', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');
        $text = $r['whatsapp']['text'];

        inbound('919847022222', $text, null)->assertStatus(400);
        inbound('919847022222', $text, 'whsec_wrong')->assertStatus(400);
        inbound('919847022222', $text, 'whsec_test', time() - 3600)->assertStatus(400);

        config(['whatsapp.inbound.secret' => '']);
        inbound('919847022222', $text, '')->assertStatus(400);

        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'pending');
    });

    it('ignores other events and an expired attempt', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');

        inbound('919847022222', $r['whatsapp']['text'], event: 'message.status')->assertOk();
        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'pending');

        $this->travel(61)->minutes();
        inbound('919847022222', $r['whatsapp']['text'])->assertOk();
        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'expired');
    });

    it('signs in directly after the student messages us', function () {
        $student = makeStudent(4);
        $student->account->forceFill(['phone' => '9847011111'])->save();

        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847011111', 'purpose' => 'login'])->json('data');
        inbound('919847011111', $r['whatsapp']['text'])->assertOk();

        $this->postJson('/api/v1/auth/phone/login', ['reference' => $r['reference']])
            ->assertOk()->assertJsonPath('data.user.id', $student->account->id);
    });

    it('will not let a register proof sign anyone in', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');
        inbound('919847022222', $r['whatsapp']['text']);

        $this->postJson('/api/v1/auth/phone/login', ['reference' => $r['reference']])->assertStatus(422);
    });

    it('resets a password after verifying in WhatsApp', function () {
        $student = makeStudent(4);
        $student->account->forceFill(['phone' => '9847011111', 'email' => null])->save();

        $r = $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])
            ->assertOk()->assertJsonPath('data.method', 'whatsapp')->json('data');

        $body = ['login' => '9847011111', 'verification' => $r['reference'], 'password' => 'newpass99', 'password_confirmation' => 'newpass99'];

        $this->postJson('/api/v1/auth/reset-password', $body)->assertStatus(422);

        inbound('919847011111', $r['whatsapp']['text']);

        $this->postJson('/api/v1/auth/reset-password', $body)->assertOk();
        $this->postJson('/api/v1/auth/login', ['login' => '9847011111', 'password' => 'newpass99'])->assertOk();
        $this->postJson('/api/v1/auth/reset-password', $body)->assertStatus(422);
    });

    it('does not let a login proof reset a password', function () {
        $student = makeStudent(4);
        $student->account->forceFill(['phone' => '9847011111', 'email' => null])->save();

        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847011111', 'purpose' => 'login'])->json('data');
        inbound('919847011111', $r['whatsapp']['text']);

        $this->postJson('/api/v1/auth/reset-password', [
            'login' => '9847011111', 'verification' => $r['reference'],
            'password' => 'newpass99', 'password_confirmation' => 'newpass99',
        ])->assertStatus(422);
    });
});

describe('verified reply', function () {
    beforeEach(function () {
        useMethod('whatsapp');

        config(['whatsapp.enabled' => true, 'quiz.phone_verification.open_app_url' => 'https://hywill.test/app', 'quiz.whatsapp_assistant.site_url' => 'https://hywill.test']);

        QuikpairConnection::query()->create([
            'api_key' => 'qp_live_test',
            'base_url' => 'https://qp.test/api/v1/whatsapp',
            'display_phone_number' => '+91 90000 00000',
            'webhook_secret' => 'whsec_test',
        ]);

        Http::fake(fn () => Http::response(['id' => 'msg_out', 'status' => 'queued'], 202));
    });

    /** @return list<array<string, mixed>> what we asked QuikPair to send */
    function verifiedReplies(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $r): bool => str_ends_with($r->url(), '/messages'))
            ->map(fn (Request $r): array => $r->data())
            ->values()
            ->all();
    }

    it('answers a verified number with an Open app button', function (string $purpose, string $next, string $link) {
        if ($purpose === 'login') {
            makeStudent(4)->account->forceFill(['phone' => '9847022222'])->save();
        }

        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => $purpose])
            ->assertCreated()->json('data');

        inbound('919847022222', $r['whatsapp']['text'])->assertOk();

        $sent = verifiedReplies();

        expect($sent)->toHaveCount(1)
            ->and($sent[0]['to'])->toContain('919847022222')
            ->and($sent[0]['interactive']['type'])->toBe('cta_url')
            ->and($sent[0]['interactive']['body']['text'])->toContain('verified')->toContain($next)
            ->and($sent[0]['interactive']['action']['parameters']['display_text'])->toBe('Open app')
            ->and($sent[0]['interactive']['action']['parameters']['url'])->toStartWith($link);

        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'verified');
    })->with([
        'register' => ['register', 'finish creating your account', 'https://hywill.test/app'],
        'login' => ['login', 'signed in', 'https://hywill.test/auth/whatsapp?r='],
    ]);

    it('opens the app address by default, not the website home page', function () {
        // Read afresh: beforeEach sets its own address.
        $defaults = require config_path('quiz.php');

        expect(parse_url($defaults['phone_verification']['open_app_url'], PHP_URL_PATH))->toBe('/app');
    });

    it('sends no verified reply for a wrong code or the wrong phone', function () {
        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');

        inbound('919847022222', 'VERIFY AAAAAAAAAA')->assertOk();
        inbound('919847077777', $r['whatsapp']['text'])->assertOk();

        expect(verifiedReplies())->toBe([]);
    });

    it('still verifies when the reply cannot be sent', function () {
        Http::fake(fn () => Http::response(['error' => ['code' => 'server_error', 'message' => 'Down.']], 500));

        $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');

        inbound('919847022222', $r['whatsapp']['text'])->assertOk();

        $this->getJson("/api/v1/auth/phone/{$r['reference']}")->assertJsonPath('data.status', 'verified');
    });
});
