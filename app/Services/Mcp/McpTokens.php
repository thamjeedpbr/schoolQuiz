<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use Illuminate\Support\Str;

/** Bearer tokens for AI connectors. Only the SHA-256 hash is ever stored. */
final class McpTokens
{
    public const ACCESS_PREFIX = 'sq_mcp_';

    public const REFRESH_PREFIX = 'sq_mcr_';

    public const CODE_PREFIX = 'sq_mca_';

    /** @return array{0: string, 1: string} [plain token, sha256 hash] */
    public static function make(string $prefix): array
    {
        $plain = $prefix.Str::random(48);

        return [$plain, self::hash($plain)];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** What the panel shows to tell tokens apart, e.g. "sq_mcp_Ab12…". */
    public static function displayPrefix(string $plain): string
    {
        return substr($plain, 0, strlen(self::ACCESS_PREFIX) + 4);
    }
}
