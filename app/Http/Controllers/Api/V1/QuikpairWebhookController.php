<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ClaimPhoneVerification;
use App\Models\QuikpairConnection;
use App\Services\WhatsappAssistant\WhatsappAssistant;
use App\Support\AfterResponse;
use App\Support\AppSettings;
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
    public function handle(Request $request, ClaimPhoneVerification $claim): JsonResponse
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
            // A verification code is answered by the app that is waiting for it;
            // anything else is somebody talking to us.
            if (! $claim($from, $text)) {
                $this->converse($from, $messageId, null);
            }
        } elseif (($message['type'] ?? null) === 'interactive') {
            // A tap on one of the assistant's buttons or list rows.
            $reply = (array) ($message['interactive']['button_reply'] ?? $message['interactive']['list_reply'] ?? []);
            $this->converse($from, $messageId, is_string($reply['id'] ?? null) ? $reply['id'] : null);
        }

        // Same answer whether or not it matched: this endpoint must not say which
        // numbers have a verification waiting.
        return $this->ok(null, 'Handled.');
    }

    /**
     * The WhatsApp assistant's reply - sent after QuikPair has had its 200, so a
     * slow send can never make QuikPair time out and deliver the message again.
     */
    private function converse(string $from, ?string $messageId, ?string $choice): void
    {
        if (! AppSettings::whatsappAssistantEnabled()) {
            return;
        }

        AfterResponse::run(static fn () => app(WhatsappAssistant::class)->handle($from, $messageId, $choice));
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
        $secret = (string) WhatsappInbound::secret();
        $header = (string) $request->header('X-QuikPair-Signature', '');

        if ($secret === '' || $header === '') {
            return false;
        }

        $parts = [];

        foreach (explode(',', $header) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$k] = $v;
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $given = $parts['v1'] ?? '';

        if ($timestamp === 0 || abs(time() - $timestamp) > (int) config('whatsapp.inbound.tolerance_seconds')) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        return hash_equals($expected, $given);
    }
}
