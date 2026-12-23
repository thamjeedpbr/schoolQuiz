<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationPurpose;
use App\Models\PendingRegistration;
use App\Models\PhoneVerification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Keeps a completed sign-up form until its WhatsApp number is proven.
 *
 * No account exists yet: CompleteRegistration makes it from this row once the
 * family's message (or typed code) arrives, so closing the sign-up page while in
 * WhatsApp loses nothing.
 */
final class StartRegistration
{
    public function __construct(private readonly StartPhoneVerification $start) {}

    /**
     * @param  array<string, mixed>  $details  validated by StartRegistrationRequest
     * @return array{verification: PhoneVerification, whatsapp: array{number: string, text: string, url: string}|null, retry_after: int|null, registration_id: string|null}
     */
    public function __invoke(array $details, ?string $ip = null): array
    {
        $phone = (string) $details['phone'];
        $registrationId = $this->registrationId();

        $result = ($this->start)($phone, PhoneVerificationPurpose::Register, $ip, registrationId: $registrationId);

        if ($result['retry_after'] !== null) {
            return [...$result, 'registration_id' => null];
        }

        DB::transaction(function () use ($details, $phone, $registrationId, $result): void {
            // Starting again replaces the last try; its code no longer works.
            PendingRegistration::query()->where('phone', $phone)->whereNull('completed_at')->delete();

            PendingRegistration::query()->create([
                'registration_id' => $registrationId,
                'phone_verification_id' => $result['verification']->id,
                'phone' => $phone,
                'details' => [
                    ...Arr::except($details, ['password', 'password_confirmation', 'device_name']),
                    'password' => Hash::make((string) $details['password']),
                ],
            ]);
        });

        return [...$result, 'registration_id' => $registrationId];
    }

    private function registrationId(): string
    {
        do {
            $id = 'HW'.random_int(10_000_000, 99_999_999);
        } while (PendingRegistration::query()->where('registration_id', $id)->exists());

        return $id;
    }
}
