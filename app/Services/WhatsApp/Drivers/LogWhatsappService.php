<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\Feature;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Writes messages to the log instead of sending them. The safe default for
 * local and CI, and what the manager falls back to when whatsapp.enabled=false.
 */
class LogWhatsappService extends AbstractWhatsAppDriver
{
    public function name(): string
    {
        return 'log';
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
            Feature::EXISTS,
            Feature::IDEMPOTENCY,
        ];
    }

    protected function client(): PendingRequest
    {
        throw new WhatsAppException('The log driver makes no HTTP calls.', 'unsupported_feature', null, [], null, $this->name());
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse
    {
        return $this->record($to, 'text', ['text' => $text]);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse
    {
        return $this->record($to, $type, ['url' => $mediaUrl, 'caption' => $options['caption'] ?? null]);
    }

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse
    {
        return $this->record($to, 'location', compact('latitude', 'longitude'));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, string> $parameters
     */
    public function sendTemplate(string $to, string $templateName, array $parameters = [], array $options = []): WhatsAppResponse
    {
        return $this->record($to, 'template', ['name' => $templateName, 'parameters' => $parameters]);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse
    {
        return $this->record($to, 'buttons', ['body' => $body, 'buttons' => $buttons]);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $sections
     */
    public function sendList(string $to, string $body, array $sections, array $options = []): WhatsAppResponse
    {
        return $this->record($to, 'list', ['body' => $body, 'sections' => $sections]);
    }

    /** @param array<string, mixed> $payload */
    /** @param array<string, mixed> $payload */
    private function record(string $to, string $type, array $payload): WhatsAppResponse
    {
        $normalised = $this->normalise($to);
        $id = (string) Str::uuid();

        Log::channel($this->config['channel'] ?? config('logging.default'))
            ->log(
                $this->config['level'] ?? 'warning',
                "[whatsapp:log] {$type} -> {$normalised}",
                array_filter($payload, static fn ($v) => $v !== null),
            );

        return new WhatsAppResponse(
            driver: $this->name(),
            id: $id,
            waMessageId: $id,
            to: $normalised,
            status: 'sent',
            raw: ['type' => $type] + $payload,
        );
    }

    protected function toException(Response $response): WhatsAppException
    {
        return new WhatsAppException('Unreachable.', 'unknown_error', null, [], null, $this->name());
    }
}
