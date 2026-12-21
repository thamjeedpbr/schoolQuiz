<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationPurpose;
use App\Exceptions\InvalidResetCodeException;
use App\Exceptions\PhoneNotVerifiedException;
use App\Models\PasswordResetOtp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Consumes a reset code and sets the new password.
 *
 * Takes the same one field as login and forgot-password - an email address or a
 * phone number - and checks the code against whichever store issued it:
 * `password_reset_tokens` for mailed codes, `password_reset_otps` for the ones
 * sent over WhatsApp.
 *
 * Every failure - unknown account, expired code, wrong code, too many guesses -
 * raises the same exception, so the endpoint reveals nothing about which accounts
 * exist.
 */
final class ResetPassword
{
    public function __construct(
        private readonly IssueStudentToken $issueToken,
        private readonly SpendPhoneVerification $spendVerification,
    ) {}

    /**
     * @return array{user: User, token: string}
     */
    public function __invoke(string $login, string $code, string $password, ?string $verification = null): array
    {
        $user = User::findByLogin($login);

        if ($user === null || ! $user->status->canLogIn()) {
            throw new InvalidResetCodeException;
        }

        // Typed codes are checked OUTSIDE the transaction: a wrong guess bumps the
        // attempt counter, and that must survive the exception that follows it.
        if ($verification === null) {
            // Which store to check follows the same rule that decided delivery: an
            // account with an email address was mailed its code, never messaged it.
            if ($user->email !== null) {
                $this->consumeMailedCode($user, $code);
            } else {
                $this->consumeWhatsAppCode($user, $code);
            }
        }

        return DB::transaction(function () use ($user, $password, $verification): array {
            if ($verification !== null) {
                // Completed in WhatsApp: the proof must be for THIS account's number.
                try {
                    ($this->spendVerification)($verification, PhoneVerificationPurpose::Reset, (string) $user->phone);
                } catch (PhoneNotVerifiedException) {
                    throw new InvalidResetCodeException;
                }

                $user->forceFill(['phone_verified_at' => $user->phone_verified_at ?? now()]);
            }

            $user->forceFill(['password' => $password])->save();

            // A password reset is what somebody does when they think their account
            // is compromised, so every existing token dies with the old password -
            // including on whatever device the attacker is holding.
            $user->tokens()->delete();

            return [
                'user' => $user,
                'token' => ($this->issueToken)($user, $user->defaultStudent(), 'app'),
            ];
        });
    }

    /**
     * @throws InvalidResetCodeException
     */
    private function consumeMailedCode(User $user, string $code): void
    {
        $email = mb_strtolower((string) $user->email);

        $row = DB::table('password_reset_tokens')->where('email', $email)->first();

        if ($row === null) {
            throw new InvalidResetCodeException;
        }

        $expired = $row->created_at === null
            || now()->diffInMinutes($row->created_at, absolute: true) > (int) config('quiz.password_reset.expires_minutes');

        if ($expired || $row->attempts >= (int) config('quiz.password_reset.max_attempts')) {
            $this->forgetMailed($email);

            throw new InvalidResetCodeException;
        }

        if (! Hash::check($code, $row->token)) {
            // Count the miss before rejecting - a six-digit code has to burn out
            // after a handful of guesses, not merely be slowed down.
            DB::table('password_reset_tokens')->where('email', $email)->increment('attempts');

            throw new InvalidResetCodeException;
        }

        $this->forgetMailed($email);
    }

    /**
     * @throws InvalidResetCodeException
     */
    private function consumeWhatsAppCode(User $user, string $code): void
    {
        $otp = PasswordResetOtp::query()
            ->forPhone((string) $user->phone)
            ->live()
            ->latest('id')
            ->first();

        if ($otp === null) {
            throw new InvalidResetCodeException;
        }

        if (! Hash::check($code, $otp->otp_hash)) {
            // Same reasoning as the mailed path: the attempt counter is the only
            // thing between a 6-digit code and an exhaustive search.
            $otp->increment('attempts');

            throw new InvalidResetCodeException;
        }

        $otp->update(['consumed_at' => now()]);
    }

    private function forgetMailed(string $email): void
    {
        DB::table('password_reset_tokens')->where('email', $email)->delete();
    }
}
