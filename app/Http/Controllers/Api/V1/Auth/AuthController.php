<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\IssueStudentToken;
use App\Actions\RecordSignIn;
use App\Actions\RegisterStudent;
use App\Actions\ResetPassword;
use App\Actions\SendPasswordResetCode;
use App\Actions\SpendPhoneVerification;
use App\Actions\StartPhoneVerification;
use App\Actions\UpdateAccount;
use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Enums\SignInMethod;
use App\Support\AppSettings;
use App\Support\Sanitizer;
use Illuminate\Support\Facades\DB;
use App\Enums\PasswordResetDelivery;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\UpdateAccountRequest;
use App\Http\Resources\StudentResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Account authentication.
 *
 * An account logs in; a STUDENT answers questions. Login therefore returns the
 * account with its children and a token already bound to the default student, so
 * the common case - one login, one child - needs no extra step.
 *
 * @group Authentication
 */
final class AuthController extends BaseController
{
    private const STUDENT_RELATIONS = ['students.grade', 'students.school', 'students.examCategory'];

    /**
     * Create an account and its first child.
     *
     * Registration always creates exactly one student. The token that comes back
     * is already bound to that child.
     *
     * @unauthenticated
     */
    public function register(RegisterRequest $request, RegisterStudent $register, SpendPhoneVerification $spend, RecordSignIn $recordSignIn): JsonResponse
    {
        // Spending the phone proof and creating the account are one unit: a proof
        // used by a registration that then failed would strand the family.
        ['user' => $user, 'student' => $student, 'token' => $token] = DB::transaction(function () use ($request, $register, $spend): array {
            $verified = false;

            if (AppSettings::phoneVerificationMethod() !== PhoneVerificationMethod::Off && $request->filled('phone')) {
                $spend(
                    $request->string('phone_verification')->value(),
                    PhoneVerificationPurpose::Register,
                    $request->string('phone')->value(),
                );
                $verified = true;
            }

            $result = $register($request->validated(), $request->string('device_name', 'app')->value());

            if ($verified) {
                $result['user']->forceFill(['phone_verified_at' => now()])->save();
            }

            return $result;
        });

        $recordSignIn($user, $student, SignInMethod::Registered, $request->string('device_name', 'app')->value(), $request);

        return $this->created([
            'token' => $token,
            'user' => new UserResource($user->load(self::STUDENT_RELATIONS)),
            'student' => new StudentResource($student),
        ], 'Registration successful.');
    }

    /**
     * Sign in with an email address or a phone number.
     *
     * @unauthenticated
     */
    public function login(LoginRequest $request, IssueStudentToken $issueToken, RecordSignIn $recordSignIn): JsonResponse
    {
        $login = $request->string('login')->value();
        $user = User::findByLogin($login);

        if ($user === null || ! Hash::check($request->string('password')->value(), $user->password)) {
            // Deliberately one message for both cases - it must not reveal whether
            // an account exists.
            return $this->fail('These credentials do not match our records.', 401, errorCode: 'INVALID_CREDENTIALS');
        }

        if (! $user->status->canLogIn()) {
            return $this->fail('This account is not active.', 403, errorCode: 'ACCOUNT_INACTIVE');
        }

        $user->load(self::STUDENT_RELATIONS);

        // Bound to the default child, so a single-child account can start straight
        // away; a parent with several switches with POST /students/{id}/token.
        $student = $user->defaultStudent();
        $device = $request->string('device_name', 'app')->value();

        $recordSignIn(
            $user,
            $student,
            str_contains($login, '@') ? SignInMethod::PasswordEmail : SignInMethod::PasswordPhone,
            $device,
            $request,
        );

        return $this->ok([
            'token' => $issueToken($user, $student, $device),
            'user' => new UserResource($user),
            'student' => $student === null ? null : new StudentResource($student),
        ], 'Login successful.');
    }

    /**
     * Start a password reset.
     *
     * Always the same reply, whether or not the account exists - otherwise this
     * endpoint becomes a way to test which phone numbers and email addresses are
     * registered.
     *
     * @unauthenticated
     */
    public function forgotPassword(
        ForgotPasswordRequest $request,
        SendPasswordResetCode $send,
        StartPhoneVerification $startVerification,
    ): JsonResponse {
        $login = $request->string('login')->value();

        // "Verify with WhatsApp" replaces the typed code for phone resets: nothing
        // is sent, the app opens WhatsApp. Email resets are unaffected.
        if (! str_contains($login, '@') && AppSettings::phoneVerificationMethod() === PhoneVerificationMethod::Whatsapp) {
            return $this->resetByWhatsAppClaim($login, $request->ip(), $startVerification);
        }

        $delivery = $send($request->string('login')->value(), $request->ip());

        $message = match ($delivery) {
            PasswordResetDelivery::NotRegistered => 'No account uses that email address or number.',
            PasswordResetDelivery::NotOnWhatsApp => 'That number is not on WhatsApp. Check it, or use the email address on the account.',
            PasswordResetDelivery::Sent => 'A reset code is on its way.',
        };

        return $this->ok(['delivery' => $delivery->value], $message);
    }

    private function resetByWhatsAppClaim(string $login, ?string $ip, StartPhoneVerification $start): JsonResponse
    {
        $phone = Sanitizer::phone($login);
        $user = $phone === null ? null : User::query()->where('phone', $phone)->first();

        if ($user === null) {
            return $this->ok(['delivery' => PasswordResetDelivery::NotRegistered->value], 'No account uses that email address or number.');
        }

        // Suspended accounts get the neutral reply and nothing behind it.
        if (! $user->status->canLogIn()) {
            return $this->ok(['delivery' => PasswordResetDelivery::Sent->value], 'Verify with WhatsApp to continue.');
        }

        $result = $start((string) $user->phone, PhoneVerificationPurpose::Reset, $ip, $user);

        if ($result['retry_after'] !== null) {
            return $this->fail("Please wait {$result['retry_after']} seconds before trying again.", 429, errorCode: 'VERIFICATION_RATE_LIMITED');
        }

        $v = $result['verification'];

        return $this->ok([
            'delivery' => PasswordResetDelivery::Sent->value,
            'method' => $v->method->value,
            'reference' => $v->reference,
            'expires_in' => max(0, (int) now()->diffInSeconds($v->expires_at, false)),
            'whatsapp' => $result['whatsapp'],
        ], 'Verify with WhatsApp to continue.');
    }

    /**
     * Finish a password reset, and hand back a token so the app can carry on.
     *
     * @unauthenticated
     */
    public function resetPassword(ResetPasswordRequest $request, ResetPassword $reset, RecordSignIn $recordSignIn): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $reset(
            $request->identifier(),
            $request->string('code')->value(),
            $request->string('password')->value(),
            $request->filled('verification') ? $request->string('verification')->value() : null,
        );

        $user->load(self::STUDENT_RELATIONS);
        $student = $user->defaultStudent();
        $recordSignIn($user, $student, SignInMethod::PasswordReset, 'app', $request);

        return $this->ok([
            'token' => $token,
            'user' => new UserResource($user),
            'student' => $student === null ? null : new StudentResource($student),
        ], 'Password changed. Every other device has been signed out.');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return $this->ok(null, 'Logged out.');
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(new UserResource($request->user()->load(self::STUDENT_RELATIONS)));
    }

    /**
     * Add or change the account's email or WhatsApp number - sign-up asks only
     * for the number, and older accounts may lack it. Needs the current
     * password, because either can reset it; a new number needs a verification
     * proof (purpose `register`) when phone verification is on.
     */
    public function updateMe(UpdateAccountRequest $request, UpdateAccount $update): JsonResponse
    {
        /** @var User $account */
        $account = $request->user();

        /** @var array{email?: string|null, phone?: string, phone_verification?: string|null} $changes */
        $changes = $request->safe()->only(['email', 'phone', 'phone_verification']);
        $update($account, $changes);

        return $this->ok(new UserResource($account->load(self::STUDENT_RELATIONS)), 'Account updated.');
    }
}
