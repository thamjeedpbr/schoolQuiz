<?php

declare(strict_types=1);

use App\Facades\WhatsApp;
use App\Models\PhoneVerification;
use App\Models\QuikpairConnection;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const QP = 'https://backend.quikpair.com/api/v1/whatsapp';

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->admin = User::factory()->admin()->create();
    config(['whatsapp.enabled' => true]);
});

/** A QuikPair that grants a key and accepts every setup call. */
function fakeQuikpair(array $overrides = []): void
{
    Http::fake(array_merge([
        QP.'/connect/exchange' => Http::response(['key' => 'qp_wa_live_abc', 'base_url' => QP,
            'abilities' => ['messages:send', 'templates:read', 'templates:write', 'webhooks:manage'], 'allow_paid' => true]),
        QP.'/account' => Http::response(['phone_number_id' => '1098765432', 'display_phone_number' => '+91 90000 00000',
            'verified_name' => 'SchoolQuiz', 'quality_rating' => 'GREEN', 'status' => 'connected']),
        QP.'/webhook-endpoints' => Http::response(['id' => 7, 'url' => 'x', 'events' => [], 'secret' => 'whsec_from_quikpair'], 201),
        QP.'/webhook-endpoints/*' => Http::response(['success' => true]),
        QP.'/templates' => Http::sequence()
            ->push(['data' => []])
            ->push(['name' => 'schoolquiz_login_code', 'language' => 'en', 'category' => 'AUTHENTICATION', 'status' => 'PENDING'], 201),
        QP.'/messages' => Http::response(['id' => 'msg_1', 'status' => 'queued', 'to' => '919847011111'], 202),
    ], $overrides));
}

function connectQuikpair(): void
{
    $redirect = test()->actingAs(test()->admin)->post('/admin/whatsapp/connect');
    parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $q);

    test()->actingAs(test()->admin)
        ->get('/admin/whatsapp/callback?code=qpc_ok&state='.$q['state'])
        ->assertRedirect(route('admin.whatsapp.show'));
}

it('sends the admin to QuikPair with our return url, state and abilities', function () {
    $location = $this->actingAs($this->admin)->post('/admin/whatsapp/connect')->headers->get('Location');

    expect($location)->toStartWith('https://www.quikpair.com/app/whatsapp/connect-app?')
        ->and($location)->toContain('abilities%5B%5D=webhooks%3Amanage')
        ->and($location)->toContain(urlencode(route('admin.whatsapp.callback')))
        ->and($location)->toContain('state=');
});

it('connects, then registers the webhook and the OTP template by itself', function () {
    fakeQuikpair();
    connectQuikpair();

    $c = QuikpairConnection::current();
    expect($c)->not->toBeNull()
        ->and($c->api_key)->toBe('qp_wa_live_abc')
        ->and($c->number())->toBe('919000000000')
        ->and($c->phone_number_id)->toBe('1098765432')
        ->and($c->webhook_secret)->toBe('whsec_from_quikpair')
        ->and($c->otp_template_status)->toBe('PENDING');

    // Key and secret are encrypted at rest.
    $raw = DB::table('quikpair_connections')->first();
    expect($raw->api_key)->not->toContain('qp_wa_live_abc')->and($raw->webhook_secret)->not->toContain('whsec_');

    Http::assertSent(fn (Request $r) => $r->url() === QP.'/connect/exchange'
        && $r['return_url'] === route('admin.whatsapp.callback') && $r['code'] === 'qpc_ok');
    Http::assertSent(fn (Request $r) => $r->url() === QP.'/webhook-endpoints'
        && $r['url'] === route('api.v1.webhooks.quikpair')
        && in_array('message.received', $r['events'], true)
        && $r->hasHeader('Authorization', 'Bearer qp_wa_live_abc'));
    Http::assertSent(fn (Request $r) => $r->url() === QP.'/templates' && $r->method() === 'POST'
        && $r['category'] === 'AUTHENTICATION');

    $this->actingAs($this->admin)->get('/admin/whatsapp')->assertOk()
        ->assertSee('Connected to QuikPair')->assertDontSee('qp_wa_live_abc')->assertDontSee('whsec_from_quikpair');
});

it('refuses a callback whose state it did not issue', function () {
    fakeQuikpair();
    $this->actingAs($this->admin)->post('/admin/whatsapp/connect');

    $this->actingAs($this->admin)->get('/admin/whatsapp/callback?code=qpc_ok&state=forged')
        ->assertRedirect(route('admin.whatsapp.show'))->assertSessionHas('error');

    expect(QuikpairConnection::current())->toBeNull();
    Http::assertNothingSent();
});

it('keeps the connection and says why when the webhook cannot be registered', function () {
    fakeQuikpair([QP.'/webhook-endpoints' => Http::response(['error' => ['code' => 'validation_failed', 'message' => 'url must be https']], 400)]);
    connectQuikpair();

    $c = QuikpairConnection::current();
    expect($c->webhook_secret)->toBeNull()->and($c->webhook_error)->toContain('validation_failed');
    $this->actingAs($this->admin)->get('/admin/whatsapp')->assertSee('Retry setup');
});

it('is admin only', function () {
    $student = User::factory()->create();
    $student->assignRole('student');

    $this->actingAs($student)->get('/admin/whatsapp')->assertForbidden();
});

it('makes QuikPair the sender while connected, and not after disconnecting', function () {
    fakeQuikpair();
    connectQuikpair();

    expect(WhatsApp::getDefaultDriver())->toBe('quikpair');

    WhatsApp::sendText('9847011111', 'hello');
    Http::assertSent(fn (Request $r) => $r->url() === QP.'/messages'
        && $r['to'] === '919847011111' && $r['type'] === 'text'
        && $r->hasHeader('Idempotency-Key'));

    $this->actingAs($this->admin)->delete('/admin/whatsapp')->assertRedirect();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/webhook-endpoints/7'));

    expect(QuikpairConnection::current())->toBeNull();
    app()->forgetInstance('whatsapp');
    expect(WhatsApp::getDefaultDriver())->toBe(config('whatsapp.default'));
});

it('sends OTP through the approved authentication template, code in body and button', function () {
    fakeQuikpair();
    connectQuikpair();
    QuikpairConnection::current()->forceFill(['otp_template_status' => 'APPROVED'])->save();
    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'otp');

    $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->assertCreated();

    Http::assertSent(function (Request $r) {
        if ($r->url() !== QP.'/messages' || $r['type'] !== 'template') {
            return false;
        }
        $c = $r['template']['components'];

        return $r['template']['name'] === 'schoolquiz_login_code'
            && $c[0]['type'] === 'body' && $c[1]['type'] === 'button' && $c[1]['sub_type'] === 'url'
            && $c[0]['parameters'][0]['text'] === $c[1]['parameters'][0]['text']
            && preg_match('/^\d{6}$/', $c[0]['parameters'][0]['text']) === 1;
    });
});

it('verifies with WhatsApp using the connected number and the stored webhook secret', function () {
    fakeQuikpair();
    connectQuikpair();
    config(['whatsapp.inbound.secret' => null, 'whatsapp.inbound.number' => null]);
    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'whatsapp');

    $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
        ->assertCreated()->assertJsonPath('data.whatsapp.number', '919000000000')->json('data');

    $body = json_encode(['id' => 'evt_1', 'event' => 'message.received', 'data' => ['message' => [
        'phone_number_id' => '1098765432', 'from' => '919847022222', 'type' => 'text', 'text' => ['body' => $r['whatsapp']['text']],
    ]]]);
    $t = time();

    $this->call('POST', '/api/v1/webhooks/quikpair', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'whsec_from_quikpair'),
    ], $body)->assertOk();

    expect(PhoneVerification::query()->where('reference', $r['reference'])->value('verified_at'))->not->toBeNull();
});

it('ignores a message for another of the company\'s numbers', function () {
    fakeQuikpair();
    connectQuikpair();
    AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'whatsapp');

    $r = $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])->json('data');
    $body = json_encode(['id' => 'evt_1', 'event' => 'message.received', 'data' => ['message' => [
        'phone_number_id' => 'other', 'from' => '919847022222', 'type' => 'text', 'text' => ['body' => $r['whatsapp']['text']],
    ]]]);
    $t = time();

    $this->call('POST', '/api/v1/webhooks/quikpair', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'whsec_from_quikpair'),
    ], $body)->assertOk();

    expect(PhoneVerification::query()->where('reference', $r['reference'])->value('verified_at'))->toBeNull();
});

it('records the template approval from the template.status webhook', function () {
    fakeQuikpair();
    connectQuikpair();

    $body = json_encode(['id' => 'evt_2', 'event' => 'template.status', 'data' => ['template' => [
        'name' => 'schoolquiz_login_code', 'language' => 'en', 'status' => 'APPROVED',
    ]]]);
    $t = time();

    $this->call('POST', '/api/v1/webhooks/quikpair', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_QUIKPAIR_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, 'whsec_from_quikpair'),
    ], $body)->assertOk();

    expect(QuikpairConnection::current()->otpTemplateApproved())->toBeTrue();
});

describe('the guard on "Verify with WhatsApp"', function () {
    beforeEach(function () {
        // No number or secret from .env: only a connection can supply them.
        config(['whatsapp.inbound.secret' => null, 'whatsapp.inbound.number' => null]);
    });

    it('cannot be chosen before WhatsApp is connected', function () {
        $this->actingAs($this->admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'phone_verification_method' => 'whatsapp',
        ])->assertSessionHasErrors('phone_verification_method');

        expect(AppSettings::chosenPhoneVerificationMethod()->value)->toBe('off');
    });

    it('can be chosen once QuikPair is connected', function () {
        fakeQuikpair();
        connectQuikpair();

        $this->actingAs($this->admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'phone_verification_method' => 'whatsapp',
        ])->assertSessionHasNoErrors();

        $this->getJson('/api/v1/auth/phone-method')->assertJsonPath('data.method', 'whatsapp');
    });

    it('is off in practice after a disconnect, and comes back with the connection', function () {
        fakeQuikpair();
        connectQuikpair();
        AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'whatsapp');

        $this->actingAs($this->admin)->delete(route('admin.whatsapp.disconnect'));

        // No link without a number: families are simply not asked.
        $this->getJson('/api/v1/auth/phone-method')->assertJsonPath('data.method', 'off');
        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
            ->assertStatus(409)->assertJsonPath('error_code', 'PHONE_VERIFICATION_DISABLED');

        // The admin's choice is kept and shown as paused; saving other switches still works.
        expect(AppSettings::chosenPhoneVerificationMethod()->value)->toBe('whatsapp');
        $this->actingAs($this->admin)->get(route('admin.settings.index'))->assertSee('paused');
        $this->actingAs($this->admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '1',
            'phone_verification_method' => 'whatsapp',
        ])->assertSessionHasNoErrors();

        // A number and secret again - here from .env - and the choice is live.
        config(['whatsapp.inbound.secret' => 'whsec_env', 'whatsapp.inbound.number' => '919000000000']);
        $this->getJson('/api/v1/auth/phone-method')->assertJsonPath('data.method', 'whatsapp');
    });

    it('also counts a number and secret set in .env', function () {
        config(['whatsapp.inbound.secret' => 'whsec_env', 'whatsapp.inbound.number' => '+91 90000 00000']);
        AppSettings::set(AppSettings::PHONE_VERIFICATION_METHOD, 'whatsapp');

        $this->postJson('/api/v1/auth/phone/start', ['phone' => '9847022222', 'purpose' => 'register'])
            ->assertCreated()
            ->assertJsonPath('data.whatsapp.number', '919000000000');
    });
});
