<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Notifications\PasswordResetCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Issues a reset code for whoever owns the given email address or phone number.
 *
 * Returns nothing at all - deliberately. The controller replies with the same
 * message whether or not an account was found, so this endpoint cannot be used to
 * discover which email addresses and phone numbers are registered.
 */
final class SendPasswordResetCode
{
    public function __invoke(string $login): void
    {
        $user = User::findByLogin($login);

        // No account, or a phone-only account we have no way to reach: nothing to
        // do, and the caller is told the same thing either way. Kerala parents
        // often register with a phone number alone; until an SMS gateway exists,
        // those accounts are reset by an administrator.
        if ($user === null || $user->email === null || ! $user->status->canLogIn()) {
            return;
        }

        $code = $this->code();

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            [
                // Hashed: a leaked database row must not be a working reset code.
                'token' => Hash::make($code),
                'attempts' => 0,
                'created_at' => now(),
            ],
        );

        $user->notify(new PasswordResetCode($code));
    }

    /**
     * A zero-padded numeric code - typed off an email by a child, on a phone.
     */
    private function code(): string
    {
        $length = (int) config('quiz.password_reset.code_length');

        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }
}
