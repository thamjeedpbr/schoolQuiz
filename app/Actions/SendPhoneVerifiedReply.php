<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PhoneVerificationPurpose;
use App\Facades\WhatsApp;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use App\Services\WhatsappAssistant\AssistantMessages;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Answers the verification message a family just sent us, with an Open app
 * button: a welcome by name when it finished a sign-up, "you're verified" for
 * anything else.
 *
 * The button signs them in. It is a one-time link to the website
 * (IssueWhatsappSignInLink) sent only to the account's own number, good for
 * `quiz.whatsapp_assistant.link_minutes`. WhatsApp buttons only take https, so
 * "the app if it is installed, else the website" is the phone's own doing: the
 * apps claim that address (assetlinks.json / apple-app-site-association on the
 * website). A used or expired link ends on the login page.
 *
 * The family is inside WhatsApp's 24-hour window - they have just messaged us -
 * so this is an ordinary free-form reply, not a template. It is a courtesy: the
 * proof is already recorded, and a failed send is logged and nothing more.
 */
final class SendPhoneVerifiedReply
{
    public const LABEL = 'Open app';

    public function __construct(private readonly IssueWhatsappSignInLink $links) {}

    /** @param  User|null  $registered  the account this message just created */
    public function __invoke(PhoneVerification $verification, string $to, ?User $registered = null): void
    {
        try {
            $user = $registered ?? User::query()->where('phone', $verification->phone)->first();
            $user = $user?->status->canLogIn() === true ? $user : null;
            $reset = $verification->purpose === PhoneVerificationPurpose::Reset;

            $url = match (true) {
                $user === null => self::url(),
                $reset => $this->links->resetPassword($user),
                default => $this->links->signIn($user),
            };
            $footer = $user === null ? null : AssistantMessages::linkFooter($reset);
            $body = $registered !== null
                ? AssistantMessages::accountCreated($registered)
                : self::body($verification->purpose, $user !== null);

            $sender = WhatsApp::driver();

            if ($sender instanceof QuikpairWhatsappService) {
                $sender->sendLink($to, $body, self::LABEL, $url, ['footer' => $footer]);
            } else {
                // A sender with no link button: the address in the text, which
                // WhatsApp turns into a tappable link all the same.
                $sender->sendText($to, $body."\n\n".self::LABEL.': '.$url.($footer === null ? '' : "\n".$footer));
            }
        } catch (Throwable $e) {
            Log::warning('Could not send the phone-verified reply.', ['error' => $e->getMessage()]);
        }
    }

    public static function body(PhoneVerificationPurpose $purpose, bool $hasAccount = true): string
    {
        $next = match ($purpose) {
            PhoneVerificationPurpose::Register => $hasAccount
                ? 'This number already has an account. Tap below to open it.'
                : 'Go back to the app to finish creating your account.',
            PhoneVerificationPurpose::Login => 'Go back to the app - you are being signed in - or tap below.',
            PhoneVerificationPurpose::Reset => 'Go back to the app to choose your new password, or tap below.',
        };

        return "✅ *Your number is verified!*\n\n{$next}";
    }

    public static function url(): string
    {
        return (string) config('quiz.phone_verification.open_app_url');
    }
}
