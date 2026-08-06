<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Infobip WhatsApp.
 * https://www.infobip.com/docs/api/channels/whatsapp
 *
 * Not yet exercised against a live account — wired up so `WHATSAPP_DRIVER=infobip`
 * is the only change needed later.
 *
 * Infobip uses a per-message-type endpoint rather than one /messages route, and
 * the account's base URL is personal (https://xxxxx.api.infobip.com) — it must
 * be set in INFOBIP_BASE_URL, there is no shared host.
 */
class InfobipWhatsappService extends AbstractWhatsAppDriver
{
    public function name(): string
    {
        return 'infobip';
    }

    /** @return list<string> */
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
        ];
    }

    protected function client(): PendingRequest
    {
        $apiKey = $this->config['api_key'] ?? null;
        $baseUrl = $this->config['base_url'] ?? null;

        if (empty($apiKey) || empty($baseUrl) || empty($this->config['sender'])) {
            throw new WhatsAppException(
                'INFOBIP_BASE_URL, INFOBIP_API_KEY and INFOBIP_WHATSAPP_SENDER must be configured.',
                'missing_api_key',
                401,
                [],
                null,
                $this->name(),
            );
        }

        return $this->timeout()
            ->baseUrl(rtrim((string) $baseUrl, '/'))
            ->withHeaders(['Authorization' => "App {$apiKey}"]);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse
    {
        return $this->send('/whatsapp/1/message/text', $to, [
            'content' => [
                'text'       => $text,
                'previewUrl' => (bool) ($options['preview_url'] ?? false),
            ],
        ], $options);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse
    {
        // Infobip routes each media kind to its own endpoint.
        $endpoint = match ($type) {
            'video'             => '/whatsapp/1/message/video',
            'document'          => '/whatsapp/1/message/document',
            'audio'             => '/whatsapp/1/message/audio',
            'sticker'           => '/whatsapp/1/message/sticker',
            default             => '/whatsapp/1/message/image',
        };

        $content = ['mediaUrl' => $mediaUrl];

        // Audio and sticker messages carry no caption.
        if (($options['caption'] ?? null) && ! in_array($type, ['audio', 'sticker'], true)) {
            $content['caption'] = $options['caption'];
        }

        if (($options['filename'] ?? null) && $type === 'document') {
            $content['filename'] = $options['filename'];
        }

        return $this->send($endpoint, $to, ['content' => $content], $options);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse
    {
        return $this->send('/whatsapp/1/message/location', $to, [
            'content' => [
                'latitude'  => $latitude,
                'longitude' => $longitude,
            ] + $this->only($options, ['name', 'address']),
        ], $options);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, string> $parameters
     */
    public function sendTemplate(string $to, string $templateName, array $parameters = [], array $options = []): WhatsAppResponse
    {
        $normalised = $this->normalise($to);

        // The template endpoint is a bulk one and nests differently from the rest.
        $payload = [
            'messages' => [[
                'from'    => $this->config['sender'],
                'to'      => $normalised,
                'content' => [
                    'templateName' => $templateName,
                    'language'     => $options['language'] ?? $this->config['default_template_language'] ?? 'en',
                    'templateData' => [
                        'body' => ['placeholders' => array_map('strval', array_values($parameters))],
                    ],
                ],
            ]],
        ];

        $this->logSend($normalised, 'template');

        $body = $this->request('POST', '/whatsapp/1/message/template', $payload);

        return $this->toResponse($body['messages'][0] ?? $body, $normalised);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse
    {
        return $this->send('/whatsapp/1/message/interactive/buttons', $to, [
            'content' => [
                'body'   => ['text' => $body],
                'action' => [
                    'buttons' => array_map(static fn ($b) => [
                        'type'  => 'REPLY',
                        'id'    => $b['id'],
                        'title' => $b['title'],
                    ], array_values($buttons)),
                ],
            ] + $this->headerFooter($options),
        ], $options);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $sections
     */
    public function sendList(string $to, string $body, array $sections, array $options = []): WhatsAppResponse
    {
        return $this->send('/whatsapp/1/message/interactive/list', $to, [
            'content' => [
                'body'   => ['text' => $body],
                'action' => [
                    'title'    => $options['button'] ?? 'View options',
                    'sections' => array_values($sections),
                ],
            ] + $this->headerFooter($options),
        ], $options);
    }

    /** @param array<string, mixed> $options */
    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function headerFooter(array $options): array
    {
        $extra = [];

        if ($header = $options['header'] ?? null) {
            $extra['header'] = ['type' => 'TEXT', 'text' => $header];
        }

        if ($footer = $options['footer'] ?? null) {
            $extra['footer'] = ['text' => $footer];
        }

        return $extra;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $payload
     */
    private function send(string $endpoint, string $to, array $payload, array $options): WhatsAppResponse
    {
        $normalised = $this->normalise($to);

        $payload = [
            'from' => $this->config['sender'],
            'to'   => $normalised,
        ] + $payload;

        if ($messageId = $options['idempotency_key'] ?? null) {
            $payload['messageId'] = $messageId;
        }

        $this->logSend($normalised, basename($endpoint));

        return $this->toResponse($this->request('POST', $endpoint, $payload), $normalised);
    }

    /** @param array<string, mixed> $body */
    private function toResponse(array $body, string $to): WhatsAppResponse
    {
        return new WhatsAppResponse(
            driver: $this->name(),
            id: $body['messageId'] ?? null,
            waMessageId: $body['messageId'] ?? null,
            to: $body['to'] ?? $to,
            status: $body['status']['name'] ?? 'sent',
            raw: $body,
        );
    }

    protected function toException(Response $response): WhatsAppException
    {
        $error = $response->json('requestError.serviceException') ?? [];

        return new WhatsAppException(
            $error['text'] ?? 'The Infobip WhatsApp API returned an error.',
            match (true) {
                $response->status() === 401 => 'invalid_api_key',
                $response->status() === 429 => 'send_rate_limit_exceeded',
                $response->status() >= 500  => 'engine_unavailable',
                $response->status() >= 400  => 'validation_failed',
                default                     => 'unknown_error',
            },
            $response->status(),
            $error['validationErrors'] ?? [],
            $error['messageId'] ?? null,
            $this->name(),
        );
    }
}
