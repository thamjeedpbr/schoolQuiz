<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PasswordResetDelivery;
use App\Facades\WhatsApp;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Notifications\PasswordResetCode;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\Messages\AuthMessages;
use App\Support\Sanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Issues a reset code for whoever owns the given email address or phone number.
 *
 * Two channels, picked by **what the caller typed**:
 *
 *  - an **email address** gets a reset link by mail, via `password_reset_tokens`;
 *  - a **phone number** gets an OTP on WhatsApp, via `password_reset_otps`.
 *
 * Deliberately not "whatever the account has". Most accounts carry both, and
 * choosing for them means somebody who asked for WhatsApp gets an email instead,
 * at an address they may not read any more.
 *
 * Returns nothing at all - deliberately. The controller replies with the same
 * message whether or not an account was found, so this endpoint cannot be used to
 * discover which email addresses and phone numbers are registered. That rule also
 * covers failures: a WhatsApp send that fails is logged, never surfaced, because
 * "sending failed" confirms the number exists.
 */
final class SendPasswordResetCode
{
    public function __invoke(string $login, ?string $ip = null): PasswordResetDelivery
    {
        $user = User::findByLogin($login);

        if ($user === null) {
            return PasswordResetDelivery::NotRegistered;
        }

        // A suspended account is a different thing from a missing one, and saying
        // "not registered" would be a lie to somebody who does have an account.
        // It gets the neutral answer and no code - there is nothing to reset into.
        if (! $user->status->canLogIn()) {
            return PasswordResetDelivery::Sent;
        }

        // The channel follows what the CALLER TYPED, not what the account holds.
        // Type an address, get the reset link; type a number, get the OTP on
        // WhatsApp. Most accounts here carry both, and picking for them would
        // mean a parent who deliberately asked for WhatsApp gets an email
        // instead - to an address they may no longer read.
        $wantsMail = str_contains($login, '@');

        if ($wantsMail && $user->email !== null) {
            $this->byMail($user);

            return PasswordResetDelivery::Sent;
        }

        // Typed a number, but the account has none to message: fall back to mail
        // rather than dead-ending. Only reachable when someone reaches this by
        // an address that is not an address.
        if ($user->phone === null) {
            if ($user->email !== null) {
                $this->byMail($user);
            }

            return PasswordResetDelivery::Sent;
        }

        // Checked only now that we know there is somebody to message. Before
        // registration status was disclosed this had to run for every number,
        // or "not on WhatsApp" would have doubled as "not a customer".
        if (! $this->reachableOnWhatsApp($user->phone)) {
            return PasswordResetDelivery::NotOnWhatsApp;
        }

        $this->byWhatsApp($user, $ip);

        return PasswordResetDelivery::Sent;
    }

    /**
     * Is this number on WhatsApp at all?
     *
     * Only `adam` can answer - the Cloud API providers expose no such check - so
     * this degrades to "assume yes" on every other driver, and on any provider
     * error. A reachability check that fails closed would block real resets
     * whenever the provider had a bad minute, which is a worse failure than the
     * typo it is meant to catch.
     */
    private function reachableOnWhatsApp(string $login): bool
    {
        if (! WhatsApp::supports(Feature::EXISTS)) {
            return true;
        }

        $phone = Sanitizer::phone($login);

        if ($phone === null || $phone === '') {
            return true;
        }

        try {
            return WhatsApp::exists($phone);
        } catch (WhatsAppException $e) {
            Log::warning('[password-reset] WhatsApp reachability check failed', [
                'code' => $e->getErrorCode(),
                'driver' => $e->getDriver(),
            ]);

            return true;
        }
    }

    private function byMail(User $user): void
    {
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
     * Send a code over WhatsApp, unless this number has asked too recently or
     * too often today.
     *
     * The caps are not politeness. This endpoint is unauthenticated and sends on
     * our own WhatsApp number; uncapped, one script could get that number flagged
     * for spam and silence every message the app sends.
     */
    private function byWhatsApp(User $user, ?string $ip): void
    {
        $phone = $user->phone;

        if ($phone === null || $this->rateLimited($phone)) {
            return;
        }

        $code = $this->code();

        // Any earlier live code dies here. Two valid codes at once doubles the
        // guessing surface and buys nothing.
        PasswordResetOtp::query()
            ->forPhone($phone)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        PasswordResetOtp::create([
            'phone' => $phone,
            'otp_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes((int) config('quiz.password_reset.expires_minutes')),
            'request_ip' => $ip,
        ]);

        $this->deliver($user, $phone, $code);
    }

    /**
     * Sent inline rather than queued: somebody is watching the screen waiting for
     * this code, and this app has no long-running queue worker, so a queued job
     * would arrive whenever the next `queue:work` happened to run.
     */
    private function deliver(User $user, string $phone, string $code): void
    {
        try {
            WhatsApp::sendText(
                $phone,
                AuthMessages::passwordResetOtp($code, $user->name),
                // Deliberately not idempotent: a genuine resend must produce a
                // new message, and every code is unique anyway.
                ['preview_url' => false],
            );
        } catch (WhatsAppException $e) {
            Log::warning('[password-reset] WhatsApp delivery failed', [
                'code' => $e->getErrorCode(),
                'driver' => $e->getDriver(),
                'user_id' => $user->id,
            ]);
        }
    }

    /** True when this number has asked too recently, or too many times today. */
    private function rateLimited(string $phone): bool
    {
        $cooldown = (int) config('quiz.password_reset.resend_cooldown_seconds');

        $recent = PasswordResetOtp::query()
            ->forPhone($phone)
            ->where('created_at', '>', now()->subSeconds($cooldown))
            ->exists();

        if ($recent) {
            return true;
        }

        $today = PasswordResetOtp::query()
            ->forPhone($phone)
            ->where('created_at', '>', now()->subDay())
            ->count();

        return $today >= (int) config('quiz.password_reset.max_per_day');
    }

    /**
     * A zero-padded numeric code - typed off a phone screen, so the padding
     * matters: a dropped leading zero is a code that cannot be entered.
     */
    private function code(): string
    {
        $length = (int) config('quiz.password_reset.code_length');

        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }
}
