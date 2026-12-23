<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Facades\WhatsApp;
use App\Models\PhoneVerification;
use App\Models\QuikpairConnection;
use App\Models\User;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\Messages\AuthMessages;
use App\Support\AppSettings;
use App\Support\WhatsappInbound;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Opens a phone verification in whichever method the administrator chose.
 *
 *  - `otp`: a six-digit code is messaged to the number (inline - somebody is
 *    watching the screen) and the student types it back.
 *  - `whatsapp`: nothing is sent. We mint a one-time code and hand the app a
 *    wa.me link that opens WhatsApp with "VERIFY <code>" ready to send to our
 *    number; the inbound webhook (ClaimPhoneVerification) completes it.
 *
 * Callers decide whether the number SHOULD be verified (registered or not, for
 * the purpose). This only enforces the limits and the mechanics.
 */
final class StartPhoneVerification
{
    /** Unambiguous: no 0/O/1/I. 31 symbols x 10 = ~8e14 combinations. */
    private const CLAIM_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * @return array{verification: PhoneVerification, whatsapp: array{number: string, text: string, url: string}|null, retry_after: int|null}
     */
    public function __invoke(string $phone, PhoneVerificationPurpose $purpose, ?string $ip = null, ?User $user = null, ?string $registrationId = null): array
    {
        $method = AppSettings::phoneVerificationMethod();

        if ($method === PhoneVerificationMethod::Off) {
            throw new \LogicException('Phone verification is switched off.');
        }

        $wait = $this->retryAfter($phone, $purpose);

        if ($wait !== null) {
            return ['verification' => new PhoneVerification, 'whatsapp' => null, 'retry_after' => $wait];
        }

        // One live attempt per number and purpose: a second pending code only
        // widens the guessing surface.
        PhoneVerification::query()
            ->where('phone', $phone)->where('purpose', $purpose->value)
            ->whereNull('verified_at')->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $otp = null;
        $claim = null;

        if ($method === PhoneVerificationMethod::Otp) {
            $otp = $this->digits((int) config('quiz.phone_verification.otp_length'));
        } else {
            $claim = $this->claimCode();
        }

        $verification = PhoneVerification::create([
            'reference' => Str::random(48),
            'purpose' => $purpose,
            'method' => $method,
            'phone' => $phone,
            'otp_hash' => $otp !== null ? Hash::make($otp) : null,
            'claim_hash' => $claim !== null ? hash('sha256', $claim) : null,
            'expires_at' => now()->addMinutes($method->expiresMinutes()),
            'request_ip' => $ip,
        ]);

        if ($otp !== null) {
            $this->sendOtp($phone, $otp, $user);
        }

        return [
            'verification' => $verification,
            'whatsapp' => $claim !== null ? $this->link($claim, $registrationId) : null,
            'retry_after' => null,
        ];
    }

    /** Seconds until another may be started for this number, or null when one may. */
    private function retryAfter(string $phone, PhoneVerificationPurpose $purpose): ?int
    {
        // `usable_until` marks a link we issued, not an attempt somebody started: a
        // welcome message must not make the family wait to log in.
        $base = PhoneVerification::query()->where('phone', $phone)->where('purpose', $purpose->value)->whereNull('usable_until');

        $today = (clone $base)->where('created_at', '>=', now()->startOfDay())->count();

        if ($today >= (int) config('quiz.phone_verification.max_per_day')) {
            return (int) now()->diffInSeconds(now()->addDay()->startOfDay());
        }

        $last = (clone $base)->latest('id')->first();
        $cooldown = (int) config('quiz.phone_verification.resend_cooldown_seconds');

        if ($last !== null && $last->created_at !== null && $last->created_at->gt(now()->subSeconds($cooldown))) {
            return max(1, (int) ceil($cooldown - $last->created_at->diffInSeconds(now())));
        }

        return null;
    }

    private function sendOtp(string $phone, string $code, ?User $user): void
    {
        $template = config('whatsapp.inbound.otp_template');
        $quikpair = QuikpairConnection::current();

        try {
            // Connected through QuikPair with its AUTHENTICATION template approved:
            // the one route that reaches a parent who has never messaged us.
            if ($quikpair !== null && $quikpair->otpTemplateApproved()) {
                WhatsApp::sendTemplate($phone, (string) $quikpair->otp_template_name, [$code], [
                    'otp' => true,
                    'language' => $quikpair->otp_template_language ?? 'en',
                ]);

                return;
            }

            if (filled($template) && WhatsApp::supports(Feature::TEMPLATE)) {
                WhatsApp::sendTemplate($phone, (string) $template, [$code]);

                return;
            }

            WhatsApp::sendText($phone, AuthMessages::verificationOtp($code), ['preview_url' => false]);
        } catch (WhatsAppException $e) {
            // Logged, never surfaced: "sending failed" would confirm the number.
            Log::warning('[phone-verification] OTP delivery failed', [
                'code' => $e->getErrorCode(),
                'driver' => $e->getDriver(),
                'user_id' => $user?->id,
            ]);
        }
    }

    /** @return array{number: string, text: string, url: string} */
    private function link(string $claim, ?string $registrationId): array
    {
        // Never empty here: AppSettings treats the mode as off without a number.
        $number = (string) WhatsappInbound::number();
        $text = $registrationId === null
            ? config('quiz.phone_verification.keyword').' '.$claim
            : AuthMessages::registrationRequest($claim, $registrationId);

        return [
            'number' => $number,
            'text' => $text,
            'url' => 'https://wa.me/'.$number.'?text='.rawurlencode($text),
        ];
    }

    private function digits(int $length): string
    {
        $out = '';

        for ($i = 0; $i < $length; $i++) {
            $out .= (string) random_int(0, 9);
        }

        return $out;
    }

    private function claimCode(): string
    {
        $out = '';
        $max = strlen(self::CLAIM_ALPHABET) - 1;

        for ($i = 0; $i < 10; $i++) {
            $out .= self::CLAIM_ALPHABET[random_int(0, $max)];
        }

        return $out;
    }
}
