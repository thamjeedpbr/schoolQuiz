<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Models\PhoneVerification;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * A sign-in (or password reset) link for the WhatsApp assistant's buttons.
 *
 * The link is an ordinary phone proof, created already verified: the family's
 * signed message from this number IS the proof - see docs/whatsapp-assistant.md.
 * So the website spends it through the endpoints it already has
 * (`auth/phone/login`, `auth/reset-password`), and nothing new can sign anybody in.
 *
 * Only ever for the account's own number, and only sent to that number.
 */
final class IssueWhatsappSignInLink
{
    /**
     * @param  string  $next  where to land once signed in, a path under /app
     */
    public function signIn(User $user, string $next = '/app'): string
    {
        $proof = $this->proof($user, PhoneVerificationPurpose::Login, (int) config('quiz.whatsapp_assistant.link_minutes'));

        return $this->site().'/auth/whatsapp?'.http_build_query(['r' => $proof->reference, 'next' => $next]);
    }

    /** The website's reset page, with the number already proven. */
    public function resetPassword(User $user): string
    {
        $proof = $this->proof($user, PhoneVerificationPurpose::Reset, (int) config('quiz.whatsapp_assistant.reset_link_minutes'));

        return $this->site().'/auth/reset-password?'.http_build_query([
            'login' => $user->phone,
            'verification' => $proof->reference,
            'via' => 'whatsapp',
        ]);
    }

    private function proof(User $user, PhoneVerificationPurpose $purpose, int $minutes): PhoneVerification
    {
        $until = now()->addMinutes(max(1, $minutes));

        return PhoneVerification::query()->create([
            'reference' => Str::random(48),
            'purpose' => $purpose,
            'method' => PhoneVerificationMethod::Whatsapp,
            'phone' => (string) $user->phone,
            'expires_at' => $until,
            'verified_at' => now(),
            'usable_until' => $until,
        ]);
    }

    private function site(): string
    {
        return (string) config('quiz.whatsapp_assistant.site_url');
    }
}
