<?php

declare(strict_types=1);

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * QuikPair WhatsApp API v1 - our own number on Meta's Cloud API, through QuikPair.
 *
 * Base URL   https://backend.quikpair.com/api/v1/whatsapp
 * Reference  Quikpair-Backend/docs/WHATSAPP_PUBLIC_API.md
 *
 * The key comes from "Connect with QuikPair" in the panel (QuikpairConnection),
 * not from .env. Cloud API rules apply: free-form messages only inside the 24-hour
 * window, templates outside it, and a template is a PAID message that QuikPair
 * refuses (`402 paid_not_allowed`) unless the key was allowed paid sends.
 *
 * Sends are queued at QuikPair and answered 202 with a `msg_` id; delivery
 * arrives later as `message.status`. Every send carries an Idempotency-Key.
 */
final class QuikpairWhatsappService extends AbstractWhatsAppDriver
{
    public function name(): string
    {
        return 'quikpair';
    }

    /** @return list<string> */
    protected function features(): array
    {
        return [
            Feature::TEXT,
            Feature::MEDIA,
            Feature::LOCATION,
            Feature::TEMPLATE,
            Feature::BUTTONS,
            Feature::LIST,
            Feature::IDEMPOTENCY,
        ];
    }

    protected function client(): PendingRequest
    {
        $key = $this->config['api_key'] ?? null;

        if (empty($key)) {
            throw new WhatsAppException(
                'QuikPair is not connected. Use System -> WhatsApp -> Connect with QuikPair.',
                'missing_api_key',
                401,
                [],
                null,
                $this->name(),
            );
        }

        return $this->timeout()
            ->baseUrl(rtrim((string) ($this->config['base_url'] ?? ''), '/'))
            ->withToken((string) $key);
    }

    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'to' => $this->normalise($to),
            'type' => 'text',
            'text' => ['body' => $text, 'preview_url' => (bool) ($options['preview_url'] ?? false)],
        ], $options);
    }

    /**
     * Put a file on WhatsApp through QuikPair (`POST /media`, the key's
     * `media:write`) and get its id to send - so WhatsApp never has to fetch
     * it from our server.
     *
     * @return string QuikPair's `med_…` id, for sendMedia()
     */
    public function uploadMedia(string $contents, string $filename, string $mime): string
    {
        try {
            $response = $this->client()->attach('file', $contents, $filename, ['Content-Type' => $mime])->post('/media');
        } catch (ConnectionException $e) {
            throw new WhatsAppException("Could not reach the {$this->name()} WhatsApp API: {$e->getMessage()}", 'network_error', null, [], null, $this->name(), $e);
        }

        if ($response->failed() || ! is_string($response->json('id'))) {
            throw $this->toException($response);
        }

        return (string) $response->json('id');
    }

    /**
     * A picture, video, audio or document - by https link, or by an id from
     * uploadMedia() (`med_…`).
     *
     * @param array<string, mixed> $options
     */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse
    {
        $media = str_starts_with($mediaUrl, 'med_') ? ['id' => $mediaUrl] : ['link' => $mediaUrl];

        if (($options['caption'] ?? null) && in_array($type, ['image', 'video', 'document'], true)) {
            $media['caption'] = $options['caption'];
        }

        if (($options['filename'] ?? null) && $type === 'document') {
            $media['filename'] = $options['filename'];
        }

        return $this->send(['to' => $this->normalise($to), 'type' => $type, $type => $media], $options);
    }

    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'to' => $this->normalise($to),
            'type' => 'location',
            'location' => ['latitude' => $latitude, 'longitude' => $longitude] + $this->only($options, ['name', 'address']),
        ], $options);
    }

    /**
     * Options beyond Meta's: `otp => true` for an AUTHENTICATION template, which
     * needs the code twice - in the body and behind the copy-code button
     * (`button`, `sub_type: url`, index 0), per QuikPair's docs.
     *
     * @param  array<array-key, string>  $parameters
     * @param  array<string, mixed>  $options
     */
    public function sendTemplate(string $to, string $templateName, array $parameters = [], array $options = []): WhatsAppResponse
    {
        $values = array_values($parameters);
        $components = [];

        if ($values !== []) {
            $components[] = ['type' => 'body', 'parameters' => $this->text($values)];
        }

        if (($options['otp'] ?? false) && $values !== []) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => $this->text([$values[0]])];
        }

        return $this->send([
            'to' => $this->normalise($to),
            'type' => 'template',
            'template' => array_filter([
                'name' => $templateName,
                'language' => ['code' => (string) ($options['language'] ?? 'en')],
                'components' => $components ?: null,
            ]),
        ], $options);
    }

    /**
     * Reply buttons - with a picture above them when `header_image` (an https
     * link) is given.
     *
     * @param  array<array-key, array<string, mixed>>  $buttons
     * @param  array<string, mixed>  $options
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'to' => $this->normalise($to),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                ...(filled($options['header_image'] ?? null) ? ['header' => ['type' => 'image', 'image' => ['link' => (string) $options['header_image']]]] : []),
                'body' => ['text' => $body],
                'action' => ['buttons' => array_map(static fn (array $b): array => [
                    'type' => 'reply',
                    'reply' => ['id' => $b['id'], 'title' => $b['title']],
                ], array_values($buttons))],
            ],
        ], $options);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $sections
     * @param  array<string, mixed>  $options
     */
    public function sendList(string $to, string $body, array $sections, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'to' => $this->normalise($to),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $body],
                ...(filled($options['footer'] ?? null) ? ['footer' => ['text' => (string) $options['footer']]] : []),
                'action' => ['button' => $options['button'] ?? 'View options', 'sections' => array_values($sections)],
            ],
        ], $options);
    }

    /**
     * A message with one link button (`cta_url`). The URL is never shown - the
     * WhatsApp assistant's sign-in links travel this way.
     *
     * @param  array<string, mixed>  $options  also `footer`
     */
    public function sendLink(string $to, string $body, string $label, string $url, array $options = []): WhatsAppResponse
    {
        $interactive = [
            'type' => 'cta_url',
            'body' => ['text' => $body],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => $label, 'url' => $url]],
        ];

        if (filled($options['footer'] ?? null)) {
            $interactive['footer'] = ['text' => (string) $options['footer']];
        }

        return $this->send(['to' => $this->normalise($to), 'type' => 'interactive', 'interactive' => $interactive], $options);
    }

    /**
     * A WhatsApp Flow (form) of our own, opened on its first screen by asking our
     * endpoint (`data_exchange`). `$token` is ours, and is how the endpoint knows
     * which number it was sent to.
     *
     * @param  array<string, mixed>  $options
     */
    public function sendFlow(string $to, string $body, string $metaFlowId, string $token, string $cta, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'to' => $this->normalise($to),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'flow',
                'body' => ['text' => $body],
                'action' => ['name' => 'flow', 'parameters' => [
                    'flow_message_version' => '3',
                    'flow_token' => $token,
                    'flow_id' => $metaFlowId,
                    'flow_cta' => $cta,
                    'flow_action' => 'data_exchange',
                ]],
            ],
        ], $options);
    }

    /**
     * @param  list<string>  $values
     * @return list<array{type: string, text: string}>
     */
    private function text(array $values): array
    {
        return array_map(static fn ($v): array => ['type' => 'text', 'text' => (string) $v], $values);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    private function send(array $payload, array $options): WhatsAppResponse
    {
        if ($replyTo = $options['reply_to'] ?? null) {
            $payload['context'] = ['message_id' => $replyTo];
        }

        if ($ref = $options['client_ref'] ?? null) {
            $payload['client_ref'] = (string) $ref;
        }

        $this->logSend((string) $payload['to'], (string) $payload['type']);

        $body = $this->request('POST', '/messages', $payload, [
            'Idempotency-Key' => (string) ($options['idempotency_key'] ?? Str::uuid()),
        ]);

        return new WhatsAppResponse(
            driver: $this->name(),
            id: isset($body['id']) ? (string) $body['id'] : null,
            waMessageId: isset($body['wamid']) ? (string) $body['wamid'] : null,
            to: (string) ($body['to'] ?? $payload['to']),
            status: (string) ($body['status'] ?? 'queued'),
            raw: $body,
        );
    }

    protected function toException(Response $response): WhatsAppException
    {
        $error = (array) ($response->json('error') ?? []);
        $code = (string) ($error['code'] ?? '');

        return new WhatsAppException(
            (string) ($error['message'] ?? 'QuikPair returned an error.'),
            match (true) {
                $code === 'invalid_api_key' => 'invalid_api_key',
                $code === 'recipient_unavailable' => 'recipient_not_on_whatsapp',
                $code === 'rate_limited' => 'send_rate_limit_exceeded',
                $code === 'outside_customer_window' => 'outside_customer_window',
                $code === 'validation_failed' => 'validation_failed',
                $response->status() >= 500 => 'engine_unavailable',
                $code !== '' => $code,
                default => 'unknown_error',
            },
            $response->status(),
            (array) ($error['details'] ?? []),
            null,
            $this->name(),
        );
    }
}
