<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationPurpose;
use App\Facades\WhatsApp;
use App\Models\PhoneVerification;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Answers the "VERIFY <code>" message a family just sent us: "you're verified",
 * with an Open app button.
 *
 * The button is one https link (`quiz.phone_verification.open_app_url`). WhatsApp
 * buttons only take https, so "open the app if it is installed, else the website"
 * is the phone's own doing: the iOS and Android apps claim that address as a
 * Universal Link / App Link (apple-app-site-association and assetlinks.json on
 * the website), and a phone without the app simply opens the page.
 *
 * The family is inside WhatsApp's 24-hour window - they have just messaged us -
 * so this is an ordinary free-form reply, not a template. It is a courtesy: the
 * proof is already recorded, and a failed send is logged and nothing more.
 */
final class SendPhoneVerifiedReply
{
    public const LABEL = 'Open app';

    public function __invoke(PhoneVerification $verification, string $to): void
    {
        try {
            $sender = WhatsApp::driver();
            $body = self::body($verification->purpose);
            $url = self::url();

            if ($sender instanceof QuikpairWhatsappService) {
                $sender->sendLink($to, $body, self::LABEL, $url);
            } else {
                // A sender with no link button: the address in the text, which
                // WhatsApp turns into a tappable link all the same.
                $sender->sendText($to, $body."\n\n".self::LABEL.': '.$url);
            }
        } catch (Throwable $e) {
            Log::warning('Could not send the phone-verified reply.', ['error' => $e->getMessage()]);
        }
    }

    public static function body(PhoneVerificationPurpose $purpose): string
    {
        $next = match ($purpose) {
            PhoneVerificationPurpose::Register => 'Go back to the app to finish creating your account.',
            PhoneVerificationPurpose::Login => 'Go back to the app - you are being signed in.',
            PhoneVerificationPurpose::Reset => 'Go back to the app to choose your new password.',
        };

        return "✅ *Your number is verified!*\n\n{$next}";
    }

    public static function url(): string
    {
        return (string) config('quiz.phone_verification.open_app_url');
    }
}
