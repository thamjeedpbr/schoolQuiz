<?php

declare(strict_types=1);

namespace App\Services\Quikpair;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * QuikPair WhatsApp public API v1, for everything that is not a message send:
 * connecting, the account, webhook endpoints and templates. Sending lives in
 * the `quikpair` WhatsApp driver.
 *
 * Reference: Quikpair-Backend/docs/WHATSAPP_PUBLIC_API.md
 */
final class QuikpairClient
{
    public function __construct(private readonly string $baseUrl, private readonly ?string $key = null) {}

    public static function fromConfig(?string $key = null, ?string $baseUrl = null): self
    {
        return new self(rtrim($baseUrl ?? (string) config('whatsapp.drivers.quikpair.base_url'), '/'), $key);
    }

    /**
     * Swap the one-time `qpc_` code from the connect redirect for an API key.
     *
     * @return array{key: string, base_url?: string, abilities?: list<string>, allow_paid?: bool}
     */
    public function exchange(string $code, string $returnUrl): array
    {
        /** @var array{key: string, base_url?: string, abilities?: list<string>, allow_paid?: bool} */
        return $this->send('POST', '/connect/exchange', ['code' => $code, 'return_url' => $returnUrl]);
    }

    /** @return array<string, mixed> */
    public function account(): array
    {
        return $this->send('GET', '/account');
    }

    /**
     * @param  list<string>  $events
     * @return array<string, mixed> includes the one-time `secret`
     */
    public function createWebhookEndpoint(string $url, array $events): array
    {
        return $this->send('POST', '/webhook-endpoints', ['url' => $url, 'events' => $events]);
    }

    public function deleteWebhookEndpoint(string $id): void
    {
        $this->send('DELETE', '/webhook-endpoints/'.rawurlencode($id));
    }

    /** @return array<string, mixed> */
    public function testWebhookEndpoint(string $id): array
    {
        return $this->send('POST', '/webhook-endpoints/'.rawurlencode($id).'/test');
    }

    /**
     * @param  array<string, mixed>  $template
     * @return array<string, mixed>
     */
    public function createTemplate(array $template): array
    {
        return $this->send('POST', '/templates', $template);
    }

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->send('GET', '/templates')['data'] ?? [];
    }

    /**
     * Our own WhatsApp Flow: QuikPair creates it at Meta and forwards its data
     * requests to `data_url`, signed with `data_secret`.
     *
     * @param  array<string, mixed>  $flow
     * @return array<string, mixed>  id, meta_flow_id, status (published|draft), validation_errors
     */
    public function createFlow(array $flow): array
    {
        return $this->send('POST', '/flows', $flow);
    }

    /** @return list<array<string, mixed>> id, name, status, categories */
    public function flows(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->send('GET', '/flows')['data'] ?? [];
    }

    public function deprecateFlow(string $id): void
    {
        $this->send('POST', '/flows/'.rawurlencode($id).'/deprecate');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $payload = []): array
    {
        try {
            $response = $this->http()->send($method, $this->baseUrl.$path, $payload === [] ? [] : ['json' => $payload]);
        } catch (ConnectionException $e) {
            throw new QuikpairException('Could not reach QuikPair: '.$e->getMessage(), 'network_error');
        }

        if ($response->failed()) {
            throw $this->error($response);
        }

        /** @var array<string, mixed> */
        return $response->json() ?? [];
    }

    private function http(): PendingRequest
    {
        $http = Http::timeout((int) config('whatsapp.timeout', 20))
            ->connectTimeout((int) config('whatsapp.connect_timeout', 10))
            ->acceptJson();

        return $this->key === null ? $http : $http->withToken($this->key);
    }

    private function error(Response $response): QuikpairException
    {
        $code = (string) ($response->json('error.code') ?? 'http_'.$response->status());
        $message = (string) ($response->json('error.message') ?? $response->json('message') ?? 'QuikPair returned '.$response->status());

        return new QuikpairException($message, $code, $response->status());
    }
}
