<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * How an account got in - one row of `sign_ins`. Shown on the admin student
 * page; nothing decides access from it.
 */
enum SignInMethod: string
{
    use HasEnumHelpers;

    /** Signed up in the app or on the website, and was signed straight in. */
    case Registered = 'registered';

    /** Signed up through the WhatsApp assistant's form or chat - no token issued. */
    case WhatsappRegistration = 'whatsapp_registration';

    case PasswordEmail = 'password_email';
    case PasswordPhone = 'password_phone';

    /** A typed WhatsApp OTP, spent on `auth/phone/login`. */
    case PhoneOtp = 'phone_otp';

    /** The family messaged us (or tapped the assistant's sign-in link). */
    case Whatsapp = 'whatsapp';

    /** Finished a password reset, which signs in on the spot. */
    case PasswordReset = 'password_reset';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Signed up',
            self::WhatsappRegistration => 'Signed up on WhatsApp',
            self::PasswordEmail => 'Email + password',
            self::PasswordPhone => 'Phone + password',
            self::PhoneOtp => 'Phone OTP',
            self::Whatsapp => 'WhatsApp verification',
            self::PasswordReset => 'Password reset',
        };
    }

    /** The phone proof that was spent, as a sign-in method. */
    public static function fromPhoneVerification(PhoneVerificationMethod $method): self
    {
        return $method === PhoneVerificationMethod::Whatsapp ? self::Whatsapp : self::PhoneOtp;
    }
}
