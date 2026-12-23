<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\PendingRegistration;
use App\Models\PhoneVerification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Turns a saved sign-up into an account, once its number is proven.
 *
 * Reached twice for one sign-up - by the WhatsApp webhook and by the page that is
 * waiting - in either order or together. The row lock makes the first create the
 * account and the second find it.
 */
final class CompleteRegistration
{
    public function __construct(private readonly RegisterStudent $register) {}

    /** The account, or null when nothing was saved or the number got an account some other way. */
    public function __invoke(PhoneVerification $verification): ?User
    {
        if ($verification->verified_at === null) {
            return null;
        }

        return DB::transaction(function () use ($verification): ?User {
            $pending = PendingRegistration::query()
                ->where('phone_verification_id', $verification->id)
                ->lockForUpdate()
                ->first();

            if ($pending === null || $pending->completed_at !== null) {
                return $pending?->account;
            }

            // Signed up through the WhatsApp assistant in the meantime.
            if ($pending->details === null || User::query()->where('phone', $pending->phone)->exists()) {
                return null;
            }

            ['user' => $user] = ($this->register)($pending->details);

            $user->forceFill(['phone_verified_at' => now()])->save();
            // RegisterStudent's token is for a caller that is not here: whoever
            // finishes the sign-up is given their own.
            $user->tokens()->delete();

            $pending->forceFill(['user_id' => $user->id, 'details' => null, 'completed_at' => now()])->save();

            return $user;
        });
    }
}
