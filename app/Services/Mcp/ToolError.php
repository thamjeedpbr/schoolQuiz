<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use RuntimeException;

/**
 * A refusal the assistant should read and act on ("not found", "not allowed",
 * "fix these fields") - returned as a tool result with isError, never as a
 * protocol error, so the model sees the message.
 */
final class ToolError extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
