<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Exceptions\UnsupportedFeatureException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Adam Innovations WhatsApp API.
 *
 * Base URL   https://wa.adaminnovations.in
 * Reference  https://wa.adaminnovations.in/docs
 * Guide      /Users/thamjeedlal/Herd/whatsapp-api/INTEGRATION.md
 *
 * Notes that matter in production:
 *  - This rides the unofficial protocol: no message templates, and buttons/lists
 *    are delivered as numbered text menus. Replies still arrive as
 *    interactive.button_reply.id, byte-identical to Meta's Cloud API, so a later
 *    move to `meta` needs no webhook changes.
 *  - Per-number cap is 20 msg/min with enforced jitter and cannot be disabled.
 *    Queue sends (see App\Jobs\SendWhatsAppMessage) rather than bursting.
 *  - An account-wide key requires session_id; a number-scoped key does not.
 *    Sending it explicitly works with both, so config('...adam.session_id') is
 *    always attached when present.
 */
class AdamWhatsappService extends AbstractWhatsAppDriver
{
    public function name(): string
    {
        return 'adam';
    }

    /** @return list<string> */
    /** @return list<string> */
    protected function features(): array
    {
        // No TEMPLATE — templates are Cloud API only.
        return [
            Feature::TEXT,
            Feature::MEDIA,
            Feature::LOCATION,
            Feature::BUTTONS,
            Feature::LIST,
            Feature::EXISTS,
            Feature::IDEMPOTENCY,
        ];
    }

    protected function client(): PendingRequest
    {
        $key = $this->config['api_key'] ?? null;

        if (empty($key)) {
            throw new WhatsAppException(
                'ADAM_WHATSAPP_API_KEY is not configured.',
                'missing_api_key',
                401,
                [],
                null,
                $this->name(),
            );
        }

        return $this->timeout()
            ->baseUrl(rtrim((string) ($this->config['base_url'] ?? 'https://wa.adaminnovations.in'), '/'))
            ->withToken($key);
    }

    /*
    |--------------------------------------------------------------------------
    | Sending
    |--------------------------------------------------------------------------
    */

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'type'        => 'text',
            'to'          => $this->normalise($to),
            'text'        => $text,
            'preview_url' => (bool) ($options['preview_url'] ?? false),
        ], $options);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse
    {
        return $this->send([
            'type'  => $type,
            'to'    => $this->normalise($to),
            'media' => ['url' => $mediaUrl],
        ] + $this->only($options, ['caption', 'filename']), $options);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'type'      => 'location',
            'to'        => $this->normalise($to),
            'latitude'  => $latitude,
            'longitude' => $longitude,
        ] + $this->only($options, ['name', 'address']), $options);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, string> $parameters
     */
    public function sendTemplate(string $to, string $templateName, array $parameters = [], array $options = []): WhatsAppResponse
    {
        // This driver rides the unofficial protocol, which has no templates at
        // all - so this is never a capability check, it is always a refusal.
        throw UnsupportedFeatureException::for($this->name(), Feature::TEMPLATE);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse
    {
        // "type" inside the interactive object is required — omitting it returns
        // 400 Invalid discriminator value.
        $interactive = [
            'type'   => 'button',
            'body'   => $body,
            'action' => ['buttons' => array_values($buttons)],
        ] + $this->only($options, ['header', 'footer']);

        return $this->send([
            'type'        => 'interactive',
            'to'          => $this->normalise($to),
            'interactive' => $interactive,
        ], $options);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $sections
     */
    public function sendList(string $to, string $body, array $sections, array $options = []): WhatsAppResponse
    {
        $interactive = [
            'type'   => 'list',
            'body'   => $body,
            'action' => [
                'button'   => $options['button'] ?? 'View options',
                'sections' => array_values($sections),
            ],
        ] + $this->only($options, ['header', 'footer']);

        return $this->send([
            'type'        => 'interactive',
            'to'          => $this->normalise($to),
            'interactive' => $interactive,
        ], $options);
    }

    /**
     * Poll message — Adam-specific, not part of the shared contract.
     *
     * @param  string[]  $pollOptions
     * @param array<string, mixed> $options
     */
    public function sendPoll(string $to, string $question, array $pollOptions, int $selectableCount = 1, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'type'              => 'poll',
            'to'                => $this->normalise($to),
            'question'          => $question,
            'options'           => array_values($pollOptions),
            'selectable_count'  => $selectableCount,
        ], $options);
    }

    /**
     * Upload and send a local file in one request (POST /v1/messages/media).
     * Nothing is retained server-side. Use when the file is not publicly hosted.
     * @param array<string, mixed> $options
     */
    public function sendFile(string $to, string $absolutePath, array $options = []): WhatsAppResponse
    {
        if (! is_readable($absolutePath)) {
            throw new WhatsAppException(
                "File [{$absolutePath}] is not readable.",
                'validation_failed',
                422,
                ['field' => 'file'],
                null,
                $this->name(),
            );
        }

        $request = $this->client()->attach('file', file_get_contents($absolutePath), basename($absolutePath));

        if ($key = $options['idempotency_key'] ?? null) {
            $request = $request->withHeaders(['Idempotency-Key' => $key]);
        }

        $form = ['to' => $this->normalise($to)]
            + $this->only($options, ['caption', 'filename', 'type', 'reply_to'])
            + $this->sessionField();

        $response = $request->post('/v1/messages/media', $form);

        if ($response->failed()) {
            throw $this->toException($response);
        }

        return $this->toResponse($response->json() ?? []);
    }

    public function exists(string $phone): bool
    {
        $normalised = $this->normalise($phone);

        try {
            $body = $this->request('GET', "/v1/contacts/{$normalised}/exists?" . http_build_query($this->sessionField()));
        } catch (WhatsAppException $e) {
            if ($e->getErrorCode() === 'recipient_not_on_whatsapp') {
                return false;
            }

            throw $e;
        }

        // Tolerate either {exists:true} or {data:{exists:true}}.
        return (bool) ($body['exists'] ?? $body['data']['exists'] ?? true);
    }

    /*
    |--------------------------------------------------------------------------
    | Sessions — operational helpers
    |--------------------------------------------------------------------------
    */

    /** Connected numbers on the account. */
    /** @return array<string, mixed> */
    public function sessions(): array
    {
        $body = $this->request('GET', '/v1/sessions');

        return $body['data'] ?? $body['sessions'] ?? $body;
    }

    /** @return array<string, mixed> */
    public function session(?string $sessionId = null): array
    {
        $id = $sessionId ?: ($this->config['session_id'] ?? null);

        if (! $id) {
            throw new WhatsAppException(
                'No session_id configured or supplied.',
                'validation_failed',
                400,
                ['field' => 'session_id'],
                null,
                $this->name(),
            );
        }

        return $this->request('GET', "/v1/sessions/{$id}");
    }

    /** True when the configured number is online and able to send. */
    public function isConnected(?string $sessionId = null): bool
    {
        try {
            $session = $this->session($sessionId);
        } catch (WhatsAppException) {
            return false;
        }

        $status = $session['status'] ?? $session['data']['status'] ?? null;

        return in_array($status, ['connected', 'open', 'online'], true);
    }

    /**
     * Verify an inbound webhook. Pass the RAW request body — re-serialised JSON
     * will not match, which is the classic integration bug.
     */
    public function verifyWebhook(string $signatureHeader, string $rawBody, int $toleranceSeconds = 300): bool
    {
        $secret = $this->config['webhook_secret'] ?? null;

        if (empty($secret) || $signatureHeader === '') {
            return false;
        }

        parse_str(str_replace(',', '&', $signatureHeader), $parts);

        $timestamp = (int) ($parts['t'] ?? 0);

        if ($timestamp === 0 || abs(time() - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        return hash_equals($expected, (string) ($parts['v1'] ?? ''));
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $payload
     */
    private function send(array $payload, array $options): WhatsAppResponse
    {
        $payload += $this->sessionField();

        if ($replyTo = $options['reply_to'] ?? null) {
            $payload['reply_to'] = $replyTo;
        }

        $headers = [];

        // Derive the key from a domain object (subscription id, notification id)
        // so a retry actually matches and does not send twice.
        if ($key = $options['idempotency_key'] ?? null) {
            $headers['Idempotency-Key'] = $key;
        }

        $this->logSend($payload['to'], $payload['type']);

        return $this->toResponse($this->request('POST', '/v1/messages', $payload, $headers));
    }

    /** @return array<string, mixed> */
    private function sessionField(): array
    {
        $sessionId = $this->config['session_id'] ?? null;

        return $sessionId ? ['session_id' => $sessionId] : [];
    }

    /** @param array<string, mixed> $body */
    private function toResponse(array $body): WhatsAppResponse
    {
        return new WhatsAppResponse(
            driver: $this->name(),
            id: $body['id'] ?? null,
            waMessageId: $body['wa_message_id'] ?? null,
            to: $body['to'] ?? null,
            status: $body['status'] ?? 'sent',
            raw: $body,
        );
    }

    protected function toException(Response $response): WhatsAppException
    {
        $error = $response->json('error') ?? [];

        return new WhatsAppException(
            $error['message'] ?? 'The Adam WhatsApp API returned an error.',
            $error['code'] ?? 'unknown_error',
            $response->status(),
            $error['details'] ?? [],
            $error['request_id'] ?? null,
            $this->name(),
        );
    }
}
