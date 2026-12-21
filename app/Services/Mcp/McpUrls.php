<?php

declare(strict_types=1);

namespace App\Services\Mcp;

/** Public URLs of the MCP server and its OAuth authorization server. */
final class McpUrls
{
    public static function base(): string
    {
        $configured = (string) config('mcp.base_url');

        return rtrim($configured !== '' ? $configured : request()->getSchemeAndHttpHost(), '/');
    }

    /** The MCP endpoint, which is also the OAuth "resource" (RFC 8707). */
    public static function resource(): string
    {
        return self::base().'/mcp';
    }

    public static function issuer(): string
    {
        return self::base();
    }

    public static function protectedResourceMetadata(): string
    {
        return self::base().'/.well-known/oauth-protected-resource/mcp';
    }
}
