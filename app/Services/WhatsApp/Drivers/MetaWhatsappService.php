<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Meta WhatsApp Cloud API (official).
 * https://developers.facebook.com/docs/whatsapp/cloud-api
 *
 * Not yet exercised against a live WABA — wired up so `WHATSAPP_DRIVER=meta`
 * is the only change needed when the account is provisioned.
 *
 * Differences from `adam` worth knowing before switching:
 *  - Business-initiated messages outside the 24h customer service window MUST
 *    use an approved template. sendText() to a cold contact will be rejected.
 *  - There is no "is this number on WhatsApp" endpoint, so exists() returns true.
 *  - Buttons and lists render as real tappable UI.
 */
class MetaWhatsappService extends AbstractWhatsAppDriver
{
    public function name(): string
    {
        return 'meta';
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
        $token = $this->config['access_token'] ?? null;
        $phoneNumberId = $this->config['phone_number_id'] ?? null;

        if (empty($token) || empty($phoneNumberId)) {
            throw new WhatsAppException(
                'META_WHATSAPP_ACCESS_TOKEN and META_WHATSAPP_PHONE_NUMBER_ID must be configured.',
                'missing_api_key',
                401,
                [],
                null,
                $this->name(),
            );
        }

        $base = rtrim((string) ($this->config['base_url'] ?? 'https://graph.facebook.com'), '/');
        $version = $this->config['version'] ?? 'v21.0';

        return $this->timeout()
            ->baseUrl("{$base}/{$version}/{$phoneNumberId}")
            ->withToken($token);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'type' => 'text',
            'to'   => $this->normalise($to),
            'text' => [
                'body'        => $text,
                'preview_url' => (bool) ($options['preview_url'] ?? false),
            ],
        ], $options);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse
    {
        $media = ['link' => $mediaUrl];

        // Meta only accepts a caption on image/video/document.
        if (($options['caption'] ?? null) && in_array($type, ['image', 'video', 'document'], true)) {
            $media['caption'] = $options['caption'];
        }

        if (($options['filename'] ?? null) && $type === 'document') {
            $media['filename'] = $options['filename'];
        }

        return $this->send([
            'type' => $type,
            'to'   => $this->normalise($to),
            $type  => $media,
        ], $options);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse
    {
        return $this->send([
            'type'     => 'location',
            'to'       => $this->normalise($to),
            'location' => [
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
        $components = [];

        if ($headerParams = $options['header_parameters'] ?? []) {
            $components[] = [
                'type'       => 'header',
                'parameters' => $this->textParameters($headerParams),
            ];
        }

        if ($parameters) {
            $components[] = [
                'type'       => 'body',
                'parameters' => $this->textParameters($parameters),
            ];
        }

        return $this->send([
            'type'     => 'template',
            'to'       => $this->normalise($to),
            'template' => array_filter([
                'name'       => $templateName,
                'language'   => ['code' => $options['language'] ?? $this->config['default_template_language'] ?? 'en'],
                'components' => $components ?: null,
            ]),
        ], $options);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse
    {
        $interactive = [
            'type'   => 'button',
            'body'   => ['text' => $body],
            'action' => [
                'buttons' => array_map(static fn ($b) => [
                    'type'  => 'reply',
                    'reply' => ['id' => $b['id'], 'title' => $b['title']],
                ], array_values($buttons)),
            ],
        ];

        return $this->send([
            'type'        => 'interactive',
            'to'          => $this->normalise($to),
            'interactive' => $interactive + $this->headerFooter($options),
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
            'body'   => ['text' => $body],
            'action' => [
                'button'   => $options['button'] ?? 'View options',
                'sections' => array_values($sections),
            ],
        ];

        return $this->send([
            'type'        => 'interactive',
            'to'          => $this->normalise($to),
            'interactive' => $interactive + $this->headerFooter($options),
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
            $extra['header'] = ['type' => 'text', 'text' => $header];
        }

        if ($footer = $options['footer'] ?? null) {
            $extra['footer'] = ['text' => $footer];
        }

        return $extra;
    }

    /**
     * @param array<array-key, string> $values
     * @return list<array<string, mixed>>
     */
    private function textParameters(array $values): array
    {
        return array_map(static fn ($v) => ['type' => 'text', 'text' => (string) $v], array_values($values));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $payload
     */
    private function send(array $payload, array $options): WhatsAppResponse
    {
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $payload;

        if ($replyTo = $options['reply_to'] ?? null) {
            $payload['context'] = ['message_id' => $replyTo];
        }

        $this->logSend($payload['to'], $payload['type']);

        $body = $this->request('POST', '/messages', $payload);

        return new WhatsAppResponse(
            driver: $this->name(),
            id: $body['messages'][0]['id'] ?? null,
            waMessageId: $body['messages'][0]['id'] ?? null,
            to: $body['contacts'][0]['wa_id'] ?? $payload['to'],
            status: $body['messages'][0]['message_status'] ?? 'sent',
            raw: $body,
        );
    }

    /**
     * Verify an inbound webhook against the app secret
     * (X-Hub-Signature-256: sha256=<hex>). Pass the RAW body.
     */
    public function verifyWebhook(string $signatureHeader, string $rawBody): bool
    {
        $secret = $this->config['app_secret'] ?? null;

        if (empty($secret) || ! str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        return hash_equals(
            'sha256=' . hash_hmac('sha256', $rawBody, $secret),
            $signatureHeader,
        );
    }

    protected function toException(Response $response): WhatsAppException
    {
        $error = $response->json('error') ?? [];

        return new WhatsAppException(
            $error['message'] ?? 'The Meta WhatsApp Cloud API returned an error.',
            $this->translateCode((int) ($error['code'] ?? 0), $response->status()),
            $response->status(),
            $error['error_data'] ?? [],
            $error['fbtrace_id'] ?? null,
            $this->name(),
        );
    }

    /** Map Meta's numeric codes onto the shared vocabulary. */
    private function translateCode(int $code, int $status): string
    {
        return match (true) {
            in_array($code, [0, 190], true)      => 'invalid_api_key',
            $code === 131026                      => 'recipient_not_on_whatsapp',
            in_array($code, [4, 80007, 130429], true) => 'send_rate_limit_exceeded',
            $code === 131047                      => 'outside_customer_window',
            $code === 100                         => 'validation_failed',
            $status >= 500                        => 'engine_unavailable',
            default                               => 'unknown_error',
        };
    }
}
