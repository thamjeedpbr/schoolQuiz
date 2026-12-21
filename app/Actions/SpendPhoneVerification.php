<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationPurpose;
use App\Exceptions\PhoneNotVerifiedException;
use App\Models\PhoneVerification;

/**
 * Turns a proven phone number into permission to do one thing, exactly once.
 *
 * Locks the row so two simultaneous requests cannot both spend it.
 */
final class SpendPhoneVerification
{
    /**
     * @throws PhoneNotVerifiedException
     */
    public function __invoke(string $reference, PhoneVerificationPurpose $purpose, ?string $phone = null): PhoneVerification
    {
        $verification = PhoneVerification::query()
            ->where('reference', $reference)
            ->where('purpose', $purpose->value)
            ->usable()
            ->when($phone !== null, fn ($q) => $q->where('phone', $phone))
            ->lockForUpdate()
            ->first();

        if ($verification === null) {
            throw new PhoneNotVerifiedException;
        }

        $verification->forceFill(['consumed_at' => now()])->save();

        return $verification;
    }
}
