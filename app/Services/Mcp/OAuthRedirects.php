<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Mcp\McpClient;

/** Which redirect URIs an OAuth client may register and use. */
final class OAuthRedirects
{
    /** Assistant names that may only appear with a redirect to these domains. */
    public const KNOWN_CLIENTS = [
        'claude' => ['claude.ai', 'claude.com', 'anthropic.com'],
        'anthropic' => ['claude.ai', 'claude.com', 'anthropic.com'],
        'chatgpt' => ['chatgpt.com', 'openai.com'],
        'openai' => ['chatgpt.com', 'openai.com'],
        'gemini' => ['google.com', 'googleusercontent.com'],
        'google' => ['google.com', 'googleusercontent.com'],
    ];

    public static function acceptable(string $uri): bool
    {
        $parts = parse_url($uri);

        if ($parts === false || empty($parts['scheme']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        if (in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'blob', 'about'], true)) {
            return false;
        }

        if ($scheme === 'http') {
            return self::isLoopback($parts['host'] ?? '');
        }

        if ($scheme === 'https') {
            return ! empty($parts['host']);
        }

        // Private-use schemes for native apps (RFC 8252), e.g. cursor://, vscode://
        return (bool) preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme);
    }

    public static function registered(McpClient $client, string $uri): bool
    {
        if ($uri === '') {
            return false;
        }

        if (in_array($uri, $client->redirect_uris, true)) {
            return true;
        }

        // Loopback redirects may use any port (RFC 8252 §7.3).
        $p = parse_url($uri);

        if (! is_array($p) || ($p['scheme'] ?? '') !== 'http' || ! self::isLoopback($p['host'] ?? '')) {
            return false;
        }

        foreach ($client->redirect_uris as $registered) {
            $r = parse_url($registered);

            if (is_array($r) && ($r['scheme'] ?? '') === 'http' && ($r['host'] ?? '') === ($p['host'] ?? '') && ($r['path'] ?? '/') === ($p['path'] ?? '/')) {
                return true;
            }
        }

        return false;
    }

    public static function isLoopback(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
    }

    /** @param  list<string>  $domains */
    public static function hostIn(string $host, array $domains): bool
    {
        foreach ($domains as $d) {
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $uris */
    public static function guessName(array $uris): string
    {
        $host = strtolower((string) parse_url($uris[0], PHP_URL_HOST));

        return match (true) {
            self::hostIn($host, self::KNOWN_CLIENTS['claude']) => 'Claude',
            self::hostIn($host, self::KNOWN_CLIENTS['chatgpt']) => 'ChatGPT',
            self::hostIn($host, self::KNOWN_CLIENTS['gemini']) => 'Gemini',
            default => 'AI assistant',
        };
    }
}
