<?php

declare(strict_types=1);

use App\Facades\WhatsApp;
use App\Models\PasswordResetOtp;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\WhatsAppResponse;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    Notification::fake();

    $this->student = makeStudent(4);
    $this->account = $this->student->account;

    // A phone-only account: the case CLAUDE.md used to list under "not built yet",
    // where a Kerala parent registers with a WhatsApp number and no email address.
    $this->account->forceFill(['email' => null, 'phone' => '9847011111'])->save();

    $this->sent = collect();
});

/**
 * Capture what would have gone to WhatsApp and dig the code out of the body -
 * the only place a test can read it, since it is stored hashed. Same position a
 * real parent is in, holding the message.
 */
function fakeWhatsApp(bool $onWhatsApp = true, bool $canCheck = true): void
{
    WhatsApp::shouldReceive('supports')->andReturn($canCheck);
    WhatsApp::shouldReceive('exists')->andReturn($onWhatsApp);

    WhatsApp::shouldReceive('sendText')
        ->andReturnUsing(function (string $to, string $text) {
            test()->sent->push(['to' => $to, 'text' => $text]);

            return new WhatsAppResponse('log', waMessageId: 'wamid.TEST', to: $to);
        });
}

function whatsAppCode(): string
{
    preg_match('/\*(\d{6})\*/', (string) test()->sent->last()['text'], $m);

    return $m[1] ?? '';
}

describe('requesting a code by WhatsApp', function () {
    it('messages a phone-only account', function () {
        fakeWhatsApp();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();

        expect($this->sent)->toHaveCount(1)
            ->and(whatsAppCode())->toHaveLength(6);
    });

    it('accepts the number written any way a parent might type it', function (string $typed) {
        fakeWhatsApp();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => $typed])->assertOk();

        expect($this->sent)->toHaveCount(1);
    })->with(['9847011111', '09847011111', '919847011111', '+91 98470 11111']);

    it('stores the code hashed, never in the clear', function () {
        fakeWhatsApp();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();

        $otp = PasswordResetOtp::query()->firstOrFail();

        expect($otp->otp_hash)->not->toBe(whatsAppCode())
            ->and(Hash::check(whatsAppCode(), $otp->otp_hash))->toBeTrue();
    });

    it('messages the number even when the account also has an email', function () {
        // The channel follows what was typed. Nearly every account here carries
        // both, so choosing email for them would make the WhatsApp path
        // unreachable in practice - which is exactly what happened once.
        fakeWhatsApp();

        $this->account->forceFill(['email' => 'parent@example.com'])->save();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'sent');

        expect($this->sent)->toHaveCount(1)
            ->and(PasswordResetOtp::query()->count())->toBe(1);
    });

    it('emails instead when the same account is asked by address', function () {
        fakeWhatsApp();
        WhatsApp::shouldReceive('sendText')->never();

        $this->account->forceFill(['email' => 'parent@example.com'])->save();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => 'parent@example.com'])
            ->assertOk();

        expect(PasswordResetOtp::query()->count())->toBe(0);
    });

    it('says plainly when a number is not registered', function () {
        fakeWhatsApp();
        WhatsApp::shouldReceive('sendText')->never();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9000000000'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'not_registered');

        expect(PasswordResetOtp::query()->count())->toBe(0);
    });

    it('stays quiet when WhatsApp itself fails', function () {
        // A delivery failure must not reach the client: "sending failed" confirms
        // the number is registered, which is the one thing this endpoint hides.
        fakeWhatsApp();
        WhatsApp::shouldReceive('sendText')
            ->andThrow(new WhatsAppException('down', 'engine_unavailable', driver: 'log'));

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'sent');
    });
});

describe('telling the caller what it safely can', function () {
    it('rejects a number that could not belong to anyone', function (string $bad) {
        $this->postJson('/api/v1/auth/forgot-password', ['login' => $bad])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR');
    })->with(['984701', '12345678901234', '1234567890', 'not-an-email@']);

    it('says so when the number is not on WhatsApp', function () {
        fakeWhatsApp(onWhatsApp: false);

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'not_on_whatsapp');

        // Nothing was issued - the number cannot receive it.
        expect(PasswordResetOtp::query()->count())->toBe(0);
    });

    it('reports an unregistered number as unregistered, not unreachable', function () {
        // Registration is now checked first, so the answer a parent gets names
        // the problem they can act on. Reachability is only consulted once we
        // know there is somebody to message - which also saves a provider call
        // on every junk number thrown at the endpoint.
        fakeWhatsApp(onWhatsApp: false);

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9000000000'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'not_registered');
    });

    it('assumes reachable on providers that cannot check', function () {
        // Only adam answers "is this number on WhatsApp?". Everywhere else the
        // check must not block a real reset.
        fakeWhatsApp(onWhatsApp: false, canCheck: false);

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'sent');

        expect($this->sent)->toHaveCount(1);
    });

    it('assumes reachable when the check itself errors', function () {
        WhatsApp::shouldReceive('supports')->andReturn(true);
        WhatsApp::shouldReceive('exists')
            ->andThrow(new WhatsAppException('down', 'engine_unavailable', driver: 'log'));
        WhatsApp::shouldReceive('sendText')
            ->andReturn(new WhatsAppResponse('log', waMessageId: 'wamid.TEST'));

        // Failing closed would break resets during any provider wobble - worse
        // than the typo the check exists to catch.
        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'sent');
    });
});

describe('rate limiting', function () {
    it('refuses a second code inside the cooldown', function () {
        fakeWhatsApp();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();

        // Second request answers identically but sends nothing - the endpoint is
        // unauthenticated and sends on our own number.
        expect($this->sent)->toHaveCount(1)
            ->and(PasswordResetOtp::query()->count())->toBe(1);
    });

    it('stops after the daily cap', function () {
        fakeWhatsApp();

        $cap = (int) config('quiz.password_reset.max_per_day');

        for ($i = 0; $i <= $cap + 2; $i++) {
            $this->travel(2)->minutes();   // clear the cooldown, not the daily cap
            $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();
        }

        expect($this->sent->count())->toBe($cap);
    });
});

describe('using a WhatsApp code', function () {
    beforeEach(function () {
        fakeWhatsApp();
        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();
    });

    it('sets the new password and returns a working token', function () {
        $this->postJson('/api/v1/auth/reset-password', [
            'login' => '9847011111',
            'code' => whatsAppCode(),
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);

        $this->postJson('/api/v1/auth/login', [
            'login' => '9847011111',
            'password' => 'newpassword1',
        ])->assertOk();
    });

    it('cannot be replayed', function () {
        $code = whatsAppCode();

        $body = [
            'login' => '9847011111',
            'code' => $code,
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ];

        $this->postJson('/api/v1/auth/reset-password', $body)->assertOk();
        $this->postJson('/api/v1/auth/reset-password', $body)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_RESET_CODE');
    });

    it('rejects a wrong code', function () {
        $this->postJson('/api/v1/auth/reset-password', [
            'login' => '9847011111',
            'code' => '000000' === whatsAppCode() ? '111111' : '000000',
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertStatus(422)->assertJsonPath('error_code', 'INVALID_RESET_CODE');
    });

    it('burns the code after too many wrong guesses', function () {
        $wrong = '000000' === whatsAppCode() ? '111111' : '000000';

        foreach (range(1, (int) config('quiz.password_reset.max_attempts')) as $ignored) {
            $this->postJson('/api/v1/auth/reset-password', [
                'login' => '9847011111',
                'code' => $wrong,
                'password' => 'newpassword1',
                'password_confirmation' => 'newpassword1',
            ])->assertStatus(422);
        }

        // Even the right code is dead now - that is what makes a 6-digit code safe.
        $this->postJson('/api/v1/auth/reset-password', [
            'login' => '9847011111',
            'code' => whatsAppCode(),
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertStatus(422)->assertJsonPath('error_code', 'INVALID_RESET_CODE');
    });

    it('rejects an expired code', function () {
        $this->travel((int) config('quiz.password_reset.expires_minutes') + 1)->minutes();

        $this->postJson('/api/v1/auth/reset-password', [
            'login' => '9847011111',
            'code' => whatsAppCode(),
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertStatus(422)->assertJsonPath('error_code', 'INVALID_RESET_CODE');
    });

    it('signs every other device out', function () {
        // A reset is what somebody does when they think their account is taken -
        // whatever the attacker is holding has to stop working.
        $stolen = app(App\Actions\IssueStudentToken::class)($this->account, $this->student);

        $this->postJson('/api/v1/auth/reset-password', [
            'login' => '9847011111',
            'code' => whatsAppCode(),
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertOk();

        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$stolen}")
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    });
});
