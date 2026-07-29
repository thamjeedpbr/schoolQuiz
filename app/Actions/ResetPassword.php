<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\InvalidResetCodeException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Consumes a reset code and sets the new password.
 *
 * Every failure - unknown address, expired code, wrong code, too many guesses -
 * raises the same exception, so the endpoint reveals nothing about which accounts
 * exist.
 */
final class ResetPassword
{
    public function __construct(private readonly IssueStudentToken $issueToken) {}

    /**
     * @return array{user: User, token: string}
     */
    public function __invoke(string $email, string $code, string $password): array
    {
        $email = mb_strtolower($email);

        $row = DB::table('password_reset_tokens')->where('email', $email)->first();
        $user = User::query()->where('email', $email)->first();

        if ($row === null || $user === null) {
            throw new InvalidResetCodeException;
        }

        $expired = $row->created_at === null
            || now()->diffInMinutes($row->created_at, absolute: true) > (int) config('quiz.password_reset.expires_minutes');

        if ($expired || $row->attempts >= (int) config('quiz.password_reset.max_attempts')) {
            $this->forget($email);

            throw new InvalidResetCodeException;
        }

        if (! Hash::check($code, $row->token)) {
            // Count the miss before rejecting - a six-digit code has to burn out
            // after a handful of guesses, not merely be slowed down.
            DB::table('password_reset_tokens')->where('email', $email)->increment('attempts');

            throw new InvalidResetCodeException;
        }

        return DB::transaction(function () use ($user, $email, $password): array {
            $user->forceFill(['password' => $password])->save();

            $this->forget($email);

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

    private function forget(string $email): void
    {
        DB::table('password_reset_tokens')->where('email', $email)->delete();
    }
}
