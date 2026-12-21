<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Mcp\McpClient;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The validated /oauth/authorize request, carried to the admin-panel consent
 * screen as one encrypted, expiring string - so the screen needs no session
 * state and nothing in it can be edited on the way.
 */
final class AuthorizeTicket
{
    public function __construct(
        public readonly McpClient $client,
        public readonly string $redirectUri,
        public readonly ?string $state,
        public readonly string $codeChallenge,
        public readonly bool $wantsWrite,
        public readonly ?string $resource,
    ) {}

    public function seal(): string
    {
        return Crypt::encryptString((string) json_encode([
            'c' => $this->client->client_id,
            'r' => $this->redirectUri,
            's' => $this->state,
            'cc' => $this->codeChallenge,
            'w' => $this->wantsWrite,
            'res' => $this->resource,
            'exp' => now()->addSeconds((int) config('mcp.authorize_request_ttl'))->timestamp,
        ]));
    }

    public static function open(string $sealed): ?self
    {
        if ($sealed === '') {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($sealed), true);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($data) || (int) ($data['exp'] ?? 0) < now()->timestamp) {
            return null;
        }

        $client = McpClient::query()->where('client_id', (string) ($data['c'] ?? ''))->first();

        return $client === null ? null : new self(
            $client,
            (string) $data['r'],
            isset($data['s']) ? (string) $data['s'] : null,
            (string) $data['cc'],
            (bool) $data['w'],
            isset($data['res']) ? (string) $data['res'] : null,
        );
    }

    /**
     * Where to send the browser back, with these parameters added.
     *
     * @param  array<string, string|null>  $params
     */
    public function redirectWith(array $params): string
    {
        return self::withQuery($this->redirectUri, [...$params, 'state' => $this->state, 'iss' => McpUrls::issuer()]);
    }

    /** @param  array<string, string|null>  $params */
    public static function withQuery(string $uri, array $params): string
    {
        $params = array_filter($params, fn (?string $v): bool => $v !== null);

        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($params);
    }

    /**
     * The name the consent screen shows. Registration is open and the name is
     * self-chosen, so a name claiming a known assistant must come with a
     * redirect to that assistant's own domain; otherwise show the host.
     */
    public function displayName(): string
    {
        $host = strtolower((string) parse_url($this->redirectUri, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($this->redirectUri, PHP_URL_SCHEME));

        // Native apps (loopback or app:// redirects) cannot be checked by domain.
        if ($scheme !== 'https' || OAuthRedirects::isLoopback($host)) {
            return $this->client->name;
        }

        foreach (OAuthRedirects::KNOWN_CLIENTS as $brand => $domains) {
            if (str_contains(strtolower($this->client->name), $brand) && ! OAuthRedirects::hostIn($host, $domains)) {
                return "Unverified app ({$host})";
            }
        }

        return $this->client->name;
    }

    public function redirectHost(): string
    {
        return (string) (parse_url($this->redirectUri, PHP_URL_HOST) ?: parse_url($this->redirectUri, PHP_URL_SCHEME));
    }
}
