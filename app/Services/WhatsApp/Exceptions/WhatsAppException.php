<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown for any provider-side failure. Branch on getErrorCode(), never on the
 * message — every provider reserves the right to reword those.
 *
 * Codes are normalised to the Adam vocabulary so calling code stays portable:
 * invalid_api_key, session_not_connected, recipient_not_on_whatsapp,
 * send_rate_limit_exceeded, validation_failed, engine_unavailable, ...
 */
class WhatsAppException extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        string $message,
        protected string $errorCode = 'unknown_error',
        protected ?int $httpStatus = null,
        protected array $details = [],
        protected ?string $requestId = null,
        protected string $driver = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    /** @return array<string, mixed> */
    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    /** Seconds to wait before retrying, when the provider tells us. */
    public function retryAfter(): ?int
    {
        $seconds = $this->details['retry_after_seconds'] ?? $this->details['retryAfter'] ?? null;

        return $seconds !== null ? (int) $seconds : null;
    }

    /**
     * Whether retrying the same request could plausibly succeed. Bad keys and
     * validation errors never will; rate limits and outages will.
     */
    public function isRetryable(): bool
    {
        return in_array($this->errorCode, [
            'send_rate_limit_exceeded',
            'engine_unavailable',
            'session_not_connected',
            'rate_limit_exceeded',
            'network_error',
        ], true) || ($this->httpStatus !== null && $this->httpStatus >= 500);
    }
}
