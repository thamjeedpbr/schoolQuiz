<?php

declare(strict_types=1);

namespace App\Services\WhatsApp\Messages;

/**
 * WhatsApp message bodies for authentication flows - the WhatsApp counterpart
 * to app/Notifications.
 *
 * Read by a parent on a phone, so the wording stays plain and calm, in line with
 * the brand guide at ../schoolQuiz-Frontend/docs/design-system.md.
 */
final class AuthMessages
{
    public static function passwordResetOtp(string $code, ?string $name = null): string
    {
        $greeting = $name !== null && $name !== '' ? "Hello {$name}," : 'Hello,';
        $minutes = (int) config('quiz.password_reset.expires_minutes');

        return implode("\n", [
            '*SchoolQuiz password reset*',
            '',
            $greeting,
            '',
            "Your code is *{$code}*",
            '',
            "It expires in {$minutes} minutes and can be used once.",
            'If you did not ask for this, ignore this message - your password has not changed.',
        ]);
    }

    /** What a family signing up sends US: the code, and the saved sign-up it is for. */
    public static function registrationRequest(string $claim, string $registrationId): string
    {
        return implode("\n", [
            '*'.config('app.name').' registration*',
            config('quiz.phone_verification.register_keyword').' '.$claim,
            'Registration ID: '.$registrationId,
        ]);
    }

    public static function verificationOtp(string $code): string
    {
        $minutes = (int) config('quiz.phone_verification.expires_minutes');

        return implode("\n", [
            '*SchoolQuiz verification*',
            '',
            "Your code is *{$code}*",
            '',
            "It expires in {$minutes} minutes and can be used once.",
            'If you did not ask for this, ignore this message.',
        ]);
    }
}
