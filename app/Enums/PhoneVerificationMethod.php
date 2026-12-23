<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a phone number is proven to belong to whoever typed it. One site-wide
 * choice, made by an administrator under System -> Settings.
 *
 *  - `off`:      nothing is verified; the app behaves as it did before this existed.
 *  - `otp`:      we message a six-digit code and the student types it back.
 *  - `whatsapp`: the student sends us a message carrying a one-time code; our
 *                WhatsApp provider's inbound webhook tells us who sent it, and the
 *                sender's own number is the proof.
 */
enum PhoneVerificationMethod: string
{
    case Off = 'off';
    case Otp = 'otp';
    case Whatsapp = 'whatsapp';

    /** How long an unproven attempt waits for its code or message. */
    public function expiresMinutes(): int
    {
        return (int) config($this === self::Whatsapp
            ? 'quiz.phone_verification.whatsapp_expires_minutes'
            : 'quiz.phone_verification.expires_minutes');
    }

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off - do not verify phone numbers',
            self::Otp => 'OTP - send a code the student types in',
            self::Whatsapp => 'Verify with WhatsApp - the student messages us',
        };
    }
}
