<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Base for business-rule failures.
 *
 * Each subclass carries a stable machine-readable error_code and HTTP status, so
 * the Flutter/Vue clients branch on a string instead of matching prose.
 */
abstract class DomainException extends Exception
{
    /** Stable code the client can switch on. */
    abstract public function errorCode(): string;

    public function status(): int
    {
        return 400;
    }

    /**
     * Extra context merged into the response body - e.g. when the next review is due.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [];
    }

    public function render(): JsonResponse
    {
        return response()->json(array_merge([
            'success' => false,
            'message' => $this->getMessage(),
            'error_code' => $this->errorCode(),
        ], $this->context()), $this->status());
    }
}
