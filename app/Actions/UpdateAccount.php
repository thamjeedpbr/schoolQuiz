<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets the account's email and/or WhatsApp number from the profile.
 *
 * Only the keys present in `$changes` are touched. Removing the email is refused
 * when there is no phone to fall back on, so an account is never left with
 * nothing to log in with. A new number is proven with the same one-time
 * verification sign-up uses, when verification is on.
 */
final class UpdateAccount
{
    public function __construct(private readonly SpendPhoneVerification $spend) {}

    /** @param array{email?: string|null, phone?: string, phone_verification?: string|null} $changes */
    public function __invoke(User $account, array $changes): User
    {
        return DB::transaction(function () use ($account, $changes): User {
            if (array_key_exists('phone', $changes) && $changes['phone'] !== $account->phone) {
                $verified = false;

                if (AppSettings::phoneVerificationMethod() !== PhoneVerificationMethod::Off) {
                    ($this->spend)((string) ($changes['phone_verification'] ?? ''), PhoneVerificationPurpose::Register, $changes['phone']);
                    $verified = true;
                }

                $account->forceFill([
                    'phone' => $changes['phone'],
                    'phone_verified_at' => $verified ? now() : null,
                ]);
            }

            if (array_key_exists('email', $changes)) {
                if ($changes['email'] === null && blank($account->phone)) {
                    throw ValidationException::withMessages([
                        'email' => 'This account signs in with its email, so it cannot be removed.',
                    ]);
                }

                $account->forceFill(['email' => $changes['email']]);
            }

            $account->save();

            return $account;
        });
    }
}
