<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Exceptions\UnsupportedFeatureException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * MSG91 WhatsApp (Cloud API reseller).
 * https://docs.msg91.com/whatsapp
 *
 * Not yet exercised against a live account — wired up so `WHATSAPP_DRIVER=msg91`
 * is the only change needed later.
 *
 * MSG91 fronts Meta's Cloud API, so the same 24-hour-window rule applies:
 * business-initiated conversations must go out as an approved template.
 * Interactive messages are not exposed by the bulk endpoint, so buttons/lists
 * are unsupported here — check supports() before calling them.
 */
class Msg91WhatsappService extends AbstractWhatsAppDriver
{
    public function name(): string
    {
        return 'msg91';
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
        ];
    }

    protected function client(): PendingRequest
    {
        $authKey = $this->config['auth_key'] ?? null;

        if (empty($authKey) || empty($this->config['integrated_number'])) {
            throw new WhatsAppException(
                'MSG91_AUTH_KEY and MSG91_WHATSAPP_NUMBER must be configured.',
                'missing_api_key',
                401,
                [],
                null,
                $this->name(),
            );
        }

        return $this->timeout()
            ->baseUrl(rtrim((string) ($this->config['base_url'] ?? 'https://control.msg91.com'), '/'))
            ->withHeaders(['authkey' => $authKey]);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse
    {
        return $this->send($to, 'text', ['text' => ['body' => $text]]);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse
    {
        $media = ['link' => $mediaUrl];

        if ($caption = $options['caption'] ?? null) {
            $media['caption'] = $caption;
        }

        if (($options['filename'] ?? null) && $type === 'document') {
            $media['filename'] = $options['filename'];
        }

        return $this->send($to, $type, [$type => $media]);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse
    {
        return $this->send($to, 'location', [
            'location' => [
                'latitude'  => $latitude,
                'longitude' => $longitude,
            ] + $this->only($options, ['name', 'address']),
        ]);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, string> $parameters
     */
    public function sendTemplate(string $to, string $templateName, array $parameters = [], array $options = []): WhatsAppResponse
    {
        $components = [];

        if ($headerParams = $options['header_parameters'] ?? []) {
            $components[] = ['type' => 'header', 'parameters' => $this->textParameters($headerParams)];
        }

        if ($parameters) {
            $components[] = ['type' => 'body', 'parameters' => $this->textParameters($parameters)];
        }

        $template = array_filter([
            'name'       => $templateName,
            'language'   => [
                'code'   => $options['language'] ?? $this->config['default_template_language'] ?? 'en',
                'policy' => 'deterministic',
            ],
            'namespace'  => $options['namespace'] ?? $this->config['default_namespace'] ?? null,
            'components' => $components ?: null,
        ]);

        return $this->send($to, 'template', ['template' => $template]);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse
    {
        throw UnsupportedFeatureException::for($this->name(), Feature::BUTTONS);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $sections
     */
    public function sendList(string $to, string $body, array $sections, array $options = []): WhatsAppResponse
    {
        throw UnsupportedFeatureException::for($this->name(), Feature::LIST);
    }

    /**
     * @param array<array-key, string> $values
     * @return list<array<string, mixed>>
     */
    private function textParameters(array $values): array
    {
        return array_map(static fn ($v) => ['type' => 'text', 'text' => (string) $v], array_values($values));
    }

    /** @param array<string, mixed> $content */
    private function send(string $to, string $contentType, array $content): WhatsAppResponse
    {
        $normalised = $this->normalise($to);

        $payload = [
            'integrated_number' => $this->config['integrated_number'],
            'content_type'      => $contentType,
            'payload'           => [
                'messaging_product' => 'whatsapp',
                'type'              => $contentType,
                'to'                => $normalised,
            ] + $content,
        ];

        $this->logSend($normalised, $contentType);

        $body = $this->request('POST', '/api/v5/whatsapp/whatsapp-outbound-message/bulk/', $payload);

        // MSG91 answers 200 with {type: "error"} on business failures.
        if (($body['type'] ?? null) === 'error') {
            throw new WhatsAppException(
                $body['message'] ?? 'MSG91 rejected the message.',
                'validation_failed',
                200,
                $body,
                $body['request_id'] ?? null,
                $this->name(),
            );
        }

        $messageId = $body['data']['messages'][0]['id'] ?? $body['request_id'] ?? null;

        return new WhatsAppResponse(
            driver: $this->name(),
            id: $body['request_id'] ?? $messageId,
            waMessageId: $messageId,
            to: $normalised,
            status: 'sent',
            raw: $body,
        );
    }

    protected function toException(Response $response): WhatsAppException
    {
        $body = $response->json() ?? [];

        return new WhatsAppException(
            $body['message'] ?? 'The MSG91 WhatsApp API returned an error.',
            match (true) {
                $response->status() === 401 => 'invalid_api_key',
                $response->status() === 429 => 'send_rate_limit_exceeded',
                $response->status() >= 500  => 'engine_unavailable',
                $response->status() >= 400  => 'validation_failed',
                default                     => 'unknown_error',
            },
            $response->status(),
            $body['errors'] ?? [],
            $body['request_id'] ?? null,
            $this->name(),
        );
    }
}
