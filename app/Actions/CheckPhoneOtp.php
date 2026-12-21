<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationMethod;
use App\Exceptions\PhoneNotVerifiedException;
use App\Models\PhoneVerification;
use Illuminate\Support\Facades\Hash;

/**
 * Checks the six-digit code a student typed in. A wrong guess is counted before
 * it is rejected - the attempt counter is the only thing between a 6-digit code
 * and an exhaustive search.
 */
final class CheckPhoneOtp
{
    public function __invoke(string $reference, string $code): PhoneVerification
    {
        $verification = PhoneVerification::query()
            ->where('reference', $reference)
            ->where('method', PhoneVerificationMethod::Otp->value)
            ->pending()
            ->first();

        if ($verification === null || $verification->otp_hash === null) {
            throw new PhoneNotVerifiedException;
        }

        if (! Hash::check($code, $verification->otp_hash)) {
            $verification->increment('attempts');

            throw new PhoneNotVerifiedException;
        }

        $verification->forceFill(['verified_at' => now()])->save();

        return $verification;
    }
}
