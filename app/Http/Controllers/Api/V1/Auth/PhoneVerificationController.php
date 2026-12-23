<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\CheckPhoneOtp;
use App\Actions\IssueStudentToken;
use App\Actions\RecordSignIn;
use App\Actions\SpendPhoneVerification;
use App\Actions\StartPhoneVerification;
use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Enums\SignInMethod;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Auth\StartPhoneVerificationRequest;
use App\Http\Requests\Auth\VerifyPhoneOtpRequest;
use App\Http\Resources\StudentResource;
use App\Http\Resources\UserResource;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proving a phone number, by whichever method the administrator chose.
 *
 * `GET auth/phone/method` tells the app which screen to draw. `start` opens a
 * verification; `verify` (OTP) or the WhatsApp webhook completes it; the app
 * then spends the proof on registration, `login`, or password reset.
 *
 * @group Authentication
 */
final class PhoneVerificationController extends BaseController
{
    /**
     * Which verification method is switched on: off, otp or whatsapp.
     *
     * @unauthenticated
     */
    public function method(): JsonResponse
    {
        return $this->ok(['method' => AppSettings::phoneVerificationMethod()->value]);
    }

    /**
     * Begin verifying a phone number.
     *
     * With `otp` a code has been messaged and the app asks for it. With `whatsapp`
     * the reply carries a `whatsapp.url` that opens WhatsApp with the message
     * ready to send; the app then polls `GET auth/phone/{reference}`.
     *
     * @unauthenticated
     */
    public function start(StartPhoneVerificationRequest $request, StartPhoneVerification $start): JsonResponse
    {
        if (AppSettings::phoneVerificationMethod() === PhoneVerificationMethod::Off) {
            return $this->fail('Phone verification is not switched on.', 409, errorCode: 'PHONE_VERIFICATION_DISABLED');
        }

        $phone = $request->string('phone')->value();
        $purpose = PhoneVerificationPurpose::from($request->string('purpose')->value());
        $user = User::query()->where('phone', $phone)->first();

        if ($purpose === PhoneVerificationPurpose::Register && $user !== null) {
            return $this->fail('That number is already registered.', 422, ['phone' => ['That number is already registered.']], 'PHONE_TAKEN');
        }

        if ($purpose === PhoneVerificationPurpose::Login && $user === null) {
            // A deliberate product decision, the same one forgot-password makes -
            // see docs/whatsapp.md. The `auth` limiter is what bounds it.
            return $this->fail('No account uses that number.', 404, errorCode: 'NOT_REGISTERED');
        }

        if ($purpose === PhoneVerificationPurpose::Login && ! $user->status->canLogIn()) {
            // A suspended account gets a reply shaped like success and nothing
            // behind it, never "not registered".
            return $this->ok(self::payload(new PhoneVerification([
                'reference' => Str::random(48),
                'method' => AppSettings::phoneVerificationMethod(),
                'purpose' => $purpose,
                'expires_at' => now()->addMinutes(AppSettings::phoneVerificationMethod()->expiresMinutes()),
            ]), null));
        }

        $result = $start($phone, $purpose, $request->ip(), $user);

        if ($result['retry_after'] !== null) {
            return $this->fail("Please wait {$result['retry_after']} seconds before trying again.", 429, errorCode: 'VERIFICATION_RATE_LIMITED');
        }

        return $this->created(self::payload($result['verification'], $result['whatsapp']), 'Verification started.');
    }

    /**
     * Check the code a student typed in (OTP method).
     *
     * @unauthenticated
     */
    public function verify(VerifyPhoneOtpRequest $request, CheckPhoneOtp $check): JsonResponse
    {
        $check($request->string('reference')->value(), $request->string('code')->value());

        return $this->ok(['status' => 'verified'], 'Phone number verified.');
    }

    /**
     * Poll a verification. The app calls this every couple of seconds after the
     * student has been sent to WhatsApp.
     *
     * @unauthenticated
     */
    public function status(string $reference): JsonResponse
    {
        $verification = PhoneVerification::query()->where('reference', $reference)->first();

        if ($verification === null) {
            return $this->fail('Verification not found.', 404, errorCode: 'NOT_FOUND');
        }

        $status = match (true) {
            $verification->consumed_at !== null && $verification->verified_at !== null => 'used',
            $verification->verified_at !== null => 'verified',
            $verification->consumed_at !== null || $verification->expires_at->isPast() => 'expired',
            default => 'pending',
        };

        return $this->ok(['status' => $status, 'purpose' => $verification->purpose->value]);
    }

    /**
     * Sign in with a verified phone number - no password.
     *
     * @unauthenticated
     */
    public function login(Request $request, SpendPhoneVerification $spend, IssueStudentToken $issueToken, RecordSignIn $recordSignIn): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:64'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $method = SignInMethod::PhoneOtp;

        $user = DB::transaction(function () use ($spend, $data, &$method): ?User {
            $verification = $spend($data['reference'], PhoneVerificationPurpose::Login);
            $method = SignInMethod::fromPhoneVerification($verification->method);
            $user = User::query()->where('phone', $verification->phone)->first();

            if ($user === null || ! $user->status->canLogIn()) {
                // Spent either way: the proof does not outlive a failed sign-in.
                return null;
            }

            $user->forceFill(['phone_verified_at' => $user->phone_verified_at ?? now()])->save();

            return $user;
        });

        if ($user === null) {
            return $this->fail('This account is not active.', 403, errorCode: 'ACCOUNT_INACTIVE');
        }

        $user->load(['students.grade', 'students.school', 'students.examCategory']);
        $student = $user->defaultStudent();
        $device = (string) ($data['device_name'] ?? 'app');

        $recordSignIn($user, $student, $method, $device, $request);

        return $this->ok([
            'token' => $issueToken($user, $student, $device),
            'user' => new UserResource($user),
            'student' => $student === null ? null : new StudentResource($student),
        ], 'Login successful.');
    }

    /**
     * @param  array{number: string, text: string, url: string}|null  $whatsapp
     * @return array<string, mixed>
     */
    public static function payload(PhoneVerification $verification, ?array $whatsapp): array
    {
        return [
            'reference' => $verification->reference,
            'method' => $verification->method->value,
            'purpose' => $verification->purpose->value,
            'expires_in' => max(0, (int) now()->diffInSeconds($verification->expires_at, false)),
            'whatsapp' => $whatsapp,
        ];
    }
}
