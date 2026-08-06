<?php

declare(strict_types=1);

use App\Notifications\PasswordResetCode;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    Notification::fake();

    $this->student = makeStudent(4);
    $this->account = $this->student->account;
    $this->account->forceFill(['email' => 'parent@example.com', 'phone' => '9847011111'])->save();
});

/** Ask for a code and read it back out of the notification. */
function requestResetCode(string $login): string
{
    test()->postJson('/api/v1/auth/forgot-password', ['login' => $login])->assertOk();

    $code = null;

    Notification::assertSentTo(
        App\Models\User::query()->where('email', 'parent@example.com')->firstOrFail(),
        function (PasswordResetCode $notification) use (&$code): bool {
            // The code is not stored in the clear anywhere, so the notification is
            // the only place a test can get it - same as a real user.
            $code = (new ReflectionProperty($notification, 'code'))->getValue($notification);

            return true;
        },
    );

    return (string) $code;
}

describe('requesting a code', function () {
    it('emails a code to an account found by email', function () {
        $code = requestResetCode('parent@example.com');

        expect($code)->toHaveLength(6)
            ->and(DB::table('password_reset_tokens')->where('email', 'parent@example.com')->exists())->toBeTrue();
    });

    it('does not email when asked by phone number', function () {
        // Same account, different channel: a number goes to WhatsApp even when
        // the account also has an address. Covered end to end in
        // PasswordResetWhatsAppTest; here we only pin that mail stays out of it.
        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();

        Notification::assertNothingSent();
    });

    it('stores the code hashed', function () {
        $code = requestResetCode('parent@example.com');

        $stored = DB::table('password_reset_tokens')->where('email', 'parent@example.com')->value('token');

        // A leaked database row must not be a working reset code.
        expect($stored)->not->toBe($code)
            ->and(Hash::check($code, (string) $stored))->toBeTrue();
    });

    it('emails a link that carries the code to the reset screen', function () {
        $this->postJson('/api/v1/auth/forgot-password', ['login' => 'parent@example.com'])->assertOk();

        Notification::assertSentTo(
            $this->account,
            function (PasswordResetCode $notification) {
                $mail = $notification->toMail($this->account);
                $code = (new ReflectionProperty($notification, 'code'))->getValue($notification);

                // The link points at the Nuxt reset screen and prefills both
                // fields, so a parent clicks once instead of retyping anything.
                expect($mail->actionUrl)->toContain(config('quiz.password_reset.link_base'))
                    ->and($mail->actionUrl)->toContain('login=parent%40example.com')
                    ->and($mail->actionUrl)->toContain("code={$code}");

                return true;
            },
        );
    });

    it('says plainly when an address is not registered', function () {
        // A deliberate product decision: the endpoint answers "is this address
        // registered?" rather than staying blind. What bounds the resulting
        // enumeration risk is the `auth` rate limiter on the route - if that is
        // ever loosened, this is what it was holding back.
        $this->postJson('/api/v1/auth/forgot-password', ['login' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'not_registered');

        Notification::assertNothingSent();
    });

    it('does not say that about a suspended account', function () {
        // The account exists; calling it unregistered would be a lie to someone
        // who has one. No code either - there is nothing to reset into.
        $this->account->forceFill(['status' => App\Enums\UserStatus::Suspended])->save();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => 'parent@example.com'])
            ->assertOk()
            ->assertJsonPath('data.delivery', 'sent');

        Notification::assertNothingSent();
    });

    it('sends nothing for a phone-only account', function () {
        $this->account->forceFill(['email' => null])->save();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => '9847011111'])->assertOk();

        Notification::assertNothingSent();
    });

    it('sends nothing for a suspended account', function () {
        $this->account->forceFill(['status' => 'suspended'])->save();

        $this->postJson('/api/v1/auth/forgot-password', ['login' => 'parent@example.com'])->assertOk();

        Notification::assertNothingSent();
    });
});

describe('using a code', function () {
    it('sets the new password and returns a working token', function () {
        $code = requestResetCode('parent@example.com');

        $response = $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'parent@example.com',
            'code' => $code,
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ]);

        expect($response)->toBeSuccessEnvelope();

        // The token comes back bound to the account's only child, so the app
        // carries straight on rather than making the user log in again.
        expect($response->json('data.student.id'))->toBe($this->student->id);

        $this->postJson('/api/v1/auth/login', [
            'login' => 'parent@example.com',
            'password' => 'new-secret-1',
        ])->assertOk();
    });

    it('consumes the code, so it cannot be replayed', function () {
        $code = requestResetCode('parent@example.com');

        $body = [
            'email' => 'parent@example.com',
            'code' => $code,
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ];

        $this->postJson('/api/v1/auth/reset-password', $body)->assertOk();

        expect($this->postJson('/api/v1/auth/reset-password', $body))
            ->toBeErrorEnvelope('INVALID_RESET_CODE');
    });

    it('signs every other device out', function () {
        // A reset is what somebody does when they think their account is taken -
        // whatever the attacker is holding has to stop working.
        $stolen = app(App\Actions\IssueStudentToken::class)($this->account, $this->student);

        $code = requestResetCode('parent@example.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'parent@example.com',
            'code' => $code,
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ])->assertOk();

        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$stolen}")
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    });

    it('rejects a wrong code', function () {
        requestResetCode('parent@example.com');

        expect($this->postJson('/api/v1/auth/reset-password', [
            'email' => 'parent@example.com',
            'code' => '000001',
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ]))->toBeErrorEnvelope('INVALID_RESET_CODE');
    });

    it('burns the code after too many wrong guesses', function () {
        $code = requestResetCode('parent@example.com');

        // Six digits is guessable in a way a long token is not, so the code has to
        // die after a handful of misses rather than merely be slowed down.
        $wrong = $code === '000001' ? '000002' : '000001';

        for ($i = 0; $i < config('quiz.password_reset.max_attempts'); $i++) {
            $this->postJson('/api/v1/auth/reset-password', [
                'email' => 'parent@example.com',
                'code' => $wrong,
                'password' => 'new-secret-1',
                'password_confirmation' => 'new-secret-1',
            ])->assertStatus(422);
        }

        // Even the right code is now worthless.
        expect($this->postJson('/api/v1/auth/reset-password', [
            'email' => 'parent@example.com',
            'code' => $code,
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ]))->toBeErrorEnvelope('INVALID_RESET_CODE');

        expect(DB::table('password_reset_tokens')->where('email', 'parent@example.com')->exists())->toBeFalse();
    });

    it('rejects an expired code', function () {
        $code = requestResetCode('parent@example.com');

        $this->travel(config('quiz.password_reset.expires_minutes') + 1)->minutes();

        expect($this->postJson('/api/v1/auth/reset-password', [
            'email' => 'parent@example.com',
            'code' => $code,
            'password' => 'new-secret-1',
            'password_confirmation' => 'new-secret-1',
        ]))->toBeErrorEnvelope('INVALID_RESET_CODE');
    });

    it('rejects a weak or unconfirmed password', function () {
        $code = requestResetCode('parent@example.com');

        expect($this->postJson('/api/v1/auth/reset-password', [
            'email' => 'parent@example.com',
            'code' => $code,
            'password' => 'abc',
            'password_confirmation' => 'xyz',
        ]))->toBeErrorEnvelope('VALIDATION_ERROR');
    });
});
