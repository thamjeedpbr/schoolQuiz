<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationMethod;
use App\Models\PendingRegistration;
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
    /** The verification this message completed, or null when it completed none. */
    public function __invoke(string $from, string $text): ?PhoneVerification
    {
        $phone = Sanitizer::phone($from);
        $keywords = implode('|', array_map(static fn (string $key): string => preg_quote((string) config("quiz.phone_verification.{$key}"), '/'), ['keyword', 'register_keyword']));

        if ($phone === null || preg_match('/\b(?:'.$keywords.')\s+([A-Za-z0-9]{10})\b/i', $text, $m) !== 1) {
            return null;
        }

        $verification = PhoneVerification::query()
            ->where('method', PhoneVerificationMethod::Whatsapp->value)
            ->where('claim_hash', hash('sha256', strtoupper($m[1])))
            ->where('phone', $phone)
            ->pending()
            ->first();

        if ($verification === null) {
            return null;
        }

        // A saved sign-up's message names it too, and both must agree.
        $registrationId = PendingRegistration::query()->where('phone_verification_id', $verification->id)->value('registration_id');

        if ($registrationId !== null && preg_match('/\b'.$registrationId.'\b/i', $text) !== 1) {
            return null;
        }

        $verification->forceFill(['verified_at' => now()])->save();

        return $verification;
    }
}
