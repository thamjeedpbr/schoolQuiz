<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationMethod;
use App\Models\PhoneVerification;
use App\Support\Sanitizer;

/**
 * Completes a "verify with WhatsApp" attempt from an inbound message.
 *
 * Two things must agree: the one-time code in the text, and the number the
 * message came FROM. The sender number is supplied by WhatsApp itself and cannot
 * be forged by the student, which is what proves they hold the phone; the code
 * proves this message belongs to this attempt. Forwarding someone else's code
 * from another phone fails the number check.
 */
final class ClaimPhoneVerification
{
    /** Returns true when a pending verification was completed. */
    public function __invoke(string $from, string $text): bool
    {
        $phone = Sanitizer::phone($from);
        $keyword = preg_quote((string) config('quiz.phone_verification.keyword'), '/');

        if ($phone === null || preg_match('/\b'.$keyword.'\s+([A-Za-z0-9]{10})\b/i', $text, $m) !== 1) {
            return false;
        }

        $verification = PhoneVerification::query()
            ->where('method', PhoneVerificationMethod::Whatsapp->value)
            ->where('claim_hash', hash('sha256', strtoupper($m[1])))
            ->where('phone', $phone)
            ->pending()
            ->first();

        if ($verification === null) {
            return false;
        }

        $verification->forceFill(['verified_at' => now()])->save();

        return true;
    }
}
