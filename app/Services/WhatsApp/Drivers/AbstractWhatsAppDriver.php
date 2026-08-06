<?php

namespace App\Services\WhatsApp\Drivers;

use App\Services\WhatsApp\Contracts\WhatsAppDriverContract;
use App\Services\WhatsApp\Exceptions\UnsupportedFeatureException;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shared plumbing for every provider: phone normalisation, HTTP defaults,
 * feature gating and error translation. Concrete drivers only describe the
 * provider's request shape and how to read its error body.
 */
abstract class AbstractWhatsAppDriver implements WhatsAppDriverContract
{
    /** @param array<string, mixed> $config */
    /** @param array<string, mixed> $config */
    public function __construct(protected array $config) {}

    /** Capability keys this provider can serve. @return string[] */
    /** @return list<string> */
    /** @return list<string> */
    abstract protected function features(): array;

    /** Base HTTP client with auth headers already applied. */
    abstract protected function client(): PendingRequest;

    public function supports(string $feature): bool
    {
        return in_array($feature, $this->features(), true);
    }

    public function exists(string $phone): bool
    {
        // Providers without a lookup endpoint optimistically say yes rather
        // than blocking the send.
        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers for concrete drivers
    |--------------------------------------------------------------------------
    */

    /**
     * E.164 without the leading "+", which is what every provider wants.
     * Strips punctuation, drops a trunk "0", and prefixes the configured
     * country code when the number is too short to already be international.
     */
    protected function normalise(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            throw new WhatsAppException(
                'Recipient phone number is empty after normalisation.',
                'validation_failed',
                422,
                ['field' => 'to'],
                null,
                $this->name(),
            );
        }

        $country = (string) config('whatsapp.default_country_code', '91');

        // "0095..." / "00" international prefix.
        if (str_starts_with($digits, '00')) {
            return substr($digits, 2);
        }

        // National format with a trunk zero: 09544446002 -> 919544446002
        if (str_starts_with($digits, '0')) {
            return $country . ltrim($digits, '0');
        }

        // Already carries a country code (or is long enough to).
        if (strlen($digits) > 10) {
            return $digits;
        }

        return $country . $digits;
    }

    protected function guard(string $feature): void
    {
        if (! $this->supports($feature)) {
            throw UnsupportedFeatureException::for($this->name(), $feature);
        }
    }

    protected function timeout(): PendingRequest
    {
        return Http::timeout((int) config('whatsapp.timeout', 20))
            ->connectTimeout((int) config('whatsapp.connect_timeout', 10))
            ->acceptJson();
    }

    /**
     * Issue the request and hand back the decoded body, converting transport
     * and provider errors into a WhatsAppException.
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    protected function request(string $method, string $url, array $payload = [], array $headers = []): array
    {
        try {
            $response = $this->client()
                ->withHeaders($headers)
                ->send(strtoupper($method), $url, $payload ? ['json' => $payload] : []);
        } catch (ConnectionException $e) {
            throw new WhatsAppException(
                "Could not reach the {$this->name()} WhatsApp API: {$e->getMessage()}",
                'network_error',
                null,
                [],
                null,
                $this->name(),
                $e,
            );
        }

        if ($response->failed()) {
            throw $this->toException($response);
        }

        return $response->json() ?? [];
    }

    /** Translate a provider error body into the normalised exception. */
    abstract protected function toException(Response $response): WhatsAppException;

    /** @param array<string, mixed> $context */
    protected function logSend(string $to, string $type, array $context = []): void
    {
        Log::channel(config('whatsapp.drivers.log.channel') ?: config('logging.default'))
            ->debug("[whatsapp:{$this->name()}] sending {$type}", ['to' => $to] + $context);
    }

    /** Only keep keys the provider actually accepts. */
    /** @param array<string, mixed> $options */
    /**
     * @param array<string, mixed> $options
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    protected function only(array $options, array $keys): array
    {
        return array_filter(
            array_intersect_key($options, array_flip($keys)),
            static fn ($v) => $v !== null && $v !== '',
        );
    }
}
