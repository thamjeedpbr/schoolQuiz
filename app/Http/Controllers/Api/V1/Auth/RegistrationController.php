<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\CompleteRegistration;
use App\Actions\IssueStudentToken;
use App\Actions\RecordSignIn;
use App\Actions\SpendPhoneVerification;
use App\Actions\StartRegistration;
use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Enums\SignInMethod;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Auth\CheckRegistrationPhoneRequest;
use App\Http\Requests\Auth\StartRegistrationRequest;
use App\Http\Resources\StudentResource;
use App\Http\Resources\UserResource;
use App\Models\PendingRegistration;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Signing up while phone verification is on: the form is saved first, and becomes
 * an account when the number is proven - see docs/phone-verification.md.
 *
 * @group Authentication
 */
final class RegistrationController extends BaseController
{
    /**
     * Look up a number before the rest of the sign-up form is shown.
     *
     * `registered`: it has an account. `pending`: a sign-up saved from this very
     * device is waiting, and `details` fills the form in again (never the password).
     * `new`: anything else.
     *
     * Someone else's unfinished sign-up answers `new`: the details name a child and
     * their school, so only the holder of the `reference` that `auth/register/start`
     * gave out may read them back.
     *
     * @unauthenticated
     */
    public function check(CheckRegistrationPhoneRequest $request): JsonResponse
    {
        $phone = $request->string('phone')->value();

        if (User::query()->where('phone', $phone)->exists()) {
            return $this->ok(['status' => 'registered', 'details' => null]);
        }

        $pending = $request->filled('reference')
            ? PendingRegistration::query()
                ->where('phone', $phone)
                ->whereNull('completed_at')
                ->whereHas('verification', fn (Builder $q) => $q->where('reference', $request->string('reference')->value()))
                ->first()
            : null;

        return $this->ok([
            'status' => $pending?->details === null ? 'new' : 'pending',
            'details' => $pending?->formDetails(),
        ]);
    }

    /**
     * Save a sign-up and begin verifying its number.
     *
     * Takes the same fields as `auth/register` and answers like
     * `auth/phone/start`, plus the `registration_id`. With `whatsapp` the account is
     * made as soon as the family's message arrives.
     *
     * @unauthenticated
     */
    public function start(StartRegistrationRequest $request, StartRegistration $start): JsonResponse
    {
        if (AppSettings::phoneVerificationMethod() === PhoneVerificationMethod::Off) {
            return $this->fail('Phone verification is not switched on.', 409, errorCode: 'PHONE_VERIFICATION_DISABLED');
        }

        $result = $start($request->validated(), $request->ip());

        if ($result['retry_after'] !== null) {
            return $this->fail("Please wait {$result['retry_after']} seconds before trying again.", 429, errorCode: 'VERIFICATION_RATE_LIMITED');
        }

        return $this->created([
            ...PhoneVerificationController::payload($result['verification'], $result['whatsapp']),
            'registration_id' => $result['registration_id'],
        ], 'Registration saved. Verify the number to finish.');
    }

    /**
     * Sign in to the account a verified sign-up made.
     *
     * Called by the page that started it once `auth/phone/{reference}` says
     * `verified`. Works once.
     *
     * @unauthenticated
     */
    public function finish(Request $request, SpendPhoneVerification $spend, CompleteRegistration $complete, IssueStudentToken $issueToken, RecordSignIn $recordSignIn): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:64'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = DB::transaction(fn (): ?User => $complete($spend($data['reference'], PhoneVerificationPurpose::Register)));

        if ($user === null) {
            return $this->fail('That number is already registered. Please log in.', 422, errorCode: 'PHONE_TAKEN');
        }

        if (! $user->status->canLogIn()) {
            return $this->fail('This account is not active.', 403, errorCode: 'ACCOUNT_INACTIVE');
        }

        $user->load(['students.grade', 'students.school', 'students.examCategory']);
        $student = $user->defaultStudent();
        $device = (string) ($data['device_name'] ?? 'app');

        $recordSignIn($user, $student, SignInMethod::Registered, $device, $request);

        return $this->created([
            'token' => $issueToken($user, $student, $device),
            'user' => new UserResource($user),
            'student' => $student === null ? null : new StudentResource($student),
        ], 'Registration successful.');
    }
}
