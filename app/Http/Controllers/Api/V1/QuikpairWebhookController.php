<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ClaimPhoneVerification;
use App\Actions\CompleteRegistration;
use App\Actions\SendPhoneVerifiedReply;
use App\Models\QuikpairConnection;
use App\Services\WhatsappAssistant\WhatsappAssistant;
use App\Support\AfterResponse;
use App\Support\AppSettings;
use App\Support\QuikpairSignature;
use App\Support\WhatsappInbound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Quikpair telling us a customer messaged our WhatsApp number.
 *
 * Unauthenticated by necessity; authenticated in fact by the HMAC signature over
 * the RAW body (`X-QuikPair-Signature: t=<unix>,v1=<hex>`, where
 * v1 = hmac_sha256(secret, "<t>.<body>")). With no secret configured every
 * request is refused - an unsigned endpoint would let anyone verify any number.
 *
 * Answers 200 to anything signed and understood, matched or not: Quikpair retries
 * failures, and an ordinary chat message that is not a verification is not one.
 *
 * @group Authentication
 */
final class QuikpairWebhookController extends BaseController
{
    public function handle(Request $request, ClaimPhoneVerification $claim, CompleteRegistration $complete): JsonResponse
    {
        if (! $this->signatureIsValid($request)) {
            return $this->fail('Bad signature.', 400, errorCode: 'WEBHOOK_NOT_VERIFIED');
        }

        $connection = QuikpairConnection::current();

        if ($request->input('event') === 'template.status') {
            $this->templateStatus($connection, (array) $request->input('data.template', []));

            return $this->ok(null, 'Handled.');
        }

        if ($request->input('event') !== 'message.received') {
            return $this->ok(null, 'Ignored.');
        }

        /** @var array<string, mixed> $message */
        $message = (array) $request->input('data.message', []);

        $expected = $connection->phone_number_id ?? config('whatsapp.inbound.phone_number_id');

        if (filled($expected) && ($message['phone_number_id'] ?? null) !== $expected) {
            return $this->ok(null, 'Ignored.');
        }

        $from = $message['from'] ?? null;

        if (! is_string($from) || ($message['direction'] ?? 'in') !== 'in') {
            return $this->ok(null, 'Ignored.');
        }

        $messageId = is_string($message['id'] ?? null) ? $message['id'] : null;

        if (($message['type'] ?? null) === 'text' && is_string($text = $message['text']['body'] ?? null)) {
            // A verification code is answered by the app that is waiting for it,
            // and in the chat by a "verified" reply with an Open app button (sent
            // after QuikPair has had its 200); anything else is somebody talking to us.
            if (($verification = $claim($from, $text)) !== null) {
                // A saved sign-up becomes an account here. If that fails the proof
                // still stands, and the waiting page's `register/finish` tries again.
                $registered = rescue(fn () => $complete($verification));
                AfterResponse::run(static function () use ($verification, $from, $registered): void {
                    app(SendPhoneVerifiedReply::class)($verification, $from, $registered);

                    if ($registered !== null) {
                        app(WhatsappAssistant::class)->carryOnHere($from, $registered);
                    }
                });
            } else {
                $this->converse($from, $messageId, null, $text);
            }
        } elseif (($message['type'] ?? null) === 'interactive') {
            // A completed WhatsApp form (nfm_reply): the form's own endpoint has
            // already acted on it and sent what comes next.
            if (($message['interactive']['type'] ?? null) !== 'nfm_reply') {
                // A tap on one of the assistant's buttons or list rows.
                $reply = (array) ($message['interactive']['button_reply'] ?? $message['interactive']['list_reply'] ?? []);
                $this->converse($from, $messageId, is_string($reply['id'] ?? null) ? $reply['id'] : null);
            }
        } elseif (($message['type'] ?? null) === 'button') {
            // A quick-reply button on a template message.
            $payload = $message['button']['payload'] ?? null;
            $this->converse($from, $messageId, is_string($payload) && $payload !== '' ? $payload : null);
        } elseif (! in_array($message['type'] ?? null, ['reaction', 'unsupported', 'system', null], true)) {
            // Anything else - a photo, voice note, video, sticker, document,
            // location or contact - is somebody talking to us too: they get the
            // menu, never silence. (An emoji reaction to one of our messages
            // is not a message, so it gets nothing.)
            $this->converse($from, $messageId, null, '');
        }

        // Same answer whether or not it matched: this endpoint must not say which
        // numbers have a verification waiting.
        return $this->ok(null, 'Handled.');
    }

    /**
     * The WhatsApp assistant's reply - sent after QuikPair has had its 200, so a
     * slow send can never make QuikPair time out and deliver the message again.
     */
    private function converse(string $from, ?string $messageId, ?string $choice, ?string $text = null): void
    {
        if (! AppSettings::whatsappAssistantEnabled()) {
            return;
        }

        AfterResponse::run(static fn () => app(WhatsappAssistant::class)->handle($from, $messageId, $choice, $text));
    }

    /**
     * Meta's review result for the OTP template, so the panel and the OTP sender
     * learn of an approval without anybody pressing Refresh.
     *
     * @param  array<string, mixed>  $template
     */
    private function templateStatus(?QuikpairConnection $connection, array $template): void
    {
        if ($connection === null
            || ($template['name'] ?? null) !== $connection->otp_template_name
            || ($template['language'] ?? $connection->otp_template_language) !== $connection->otp_template_language) {
            return;
        }

        $connection->forceFill(['otp_template_status' => strtoupper((string) ($template['status'] ?? ''))])->save();
    }

    private function signatureIsValid(Request $request): bool
    {
        // The secret QuikPair gave us when "Connect with QuikPair" registered
        // this endpoint; QUIKPAIR_WEBHOOK_SECRET for one registered by hand.
        return QuikpairSignature::valid($request, WhatsappInbound::secret());
    }
}
