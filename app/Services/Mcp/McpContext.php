<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Mcp\McpConnection;
use App\Models\User;

/** Who a tool call acts as, and what it touched (for the audit row). */
final class McpContext
{
    public ?string $summary = null;

    public function __construct(
        public readonly User $user,
        public readonly McpConnection $connection,
    ) {}

    /** Throws the refusal the assistant sees when the panel's policy says no. */
    public function authorize(string $ability, mixed $arguments = []): void
    {
        if ($this->user->cannot($ability, $arguments)) {
            throw new ToolError(
                "Your role does not allow this ({$ability}). In the panel it is admin-only - ask an administrator.",
            );
        }
    }
}
