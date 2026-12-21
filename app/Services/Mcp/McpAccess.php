<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\UserStatus;
use App\Models\User;

/**
 * Who may connect an AI assistant: exactly who may open the admin panel
 * (EnsureAdmin). What each of them may then DO is the panel's own policies,
 * checked per tool call - a content editor's assistant cannot publish either.
 */
final class McpAccess
{
    public const ROLES = ['admin', 'super_admin', 'content_editor'];

    /** @return array{0: bool, 1: string|null} */
    public static function check(?User $user): array
    {
        if (! (bool) config('mcp.enabled')) {
            return [false, 'AI connectors are switched off on this server (MCP_ENABLED).'];
        }

        if ($user === null) {
            return [false, 'Sign in to the admin panel first.'];
        }

        if ($user->status !== UserStatus::Active) {
            return [false, 'This account is not active.'];
        }

        if (! $user->hasAnyRole(self::ROLES)) {
            return [false, 'Only administrators and content editors can connect an AI assistant.'];
        }

        return [true, null];
    }

    public static function allows(?User $user): bool
    {
        return self::check($user)[0];
    }
}
