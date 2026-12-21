<?php

declare(strict_types=1);

namespace App\Actions\Quikpair;

use App\Models\QuikpairConnection;
use App\Services\Quikpair\QuikpairClient;
use App\Services\Quikpair\QuikpairException;
use Illuminate\Support\Facades\DB;

/**
 * Finishes "Connect with QuikPair": swaps the one-time code for an API key, then
 * sets up everything else so nobody copies a value into .env -
 *
 *  1. GET /account          -> our business number (the one students message);
 *  2. POST /webhook-endpoints -> our inbound URL, and the signing secret;
 *  3. POST /templates       -> the AUTHENTICATION template OTP sends use.
 *
 * Steps 2 and 3 can fail on their own (a local http URL, a plan limit, Meta
 * refusing the template). The connection is kept anyway with the reason on it,
 * and the panel offers to retry - a half-set-up connection that says so beats a
 * failed connect that loses the key.
 */
final class ConnectQuikpair
{
    public function __construct(
        private readonly SyncQuikpairConnection $sync,
        private readonly DisconnectQuikpair $disconnect,
        private readonly SetUpWhatsappForms $forms,
    ) {}

    public function __invoke(string $code, string $returnUrl, ?int $userId = null): QuikpairConnection
    {
        $granted = QuikpairClient::fromConfig()->exchange($code, $returnUrl);

        // One connection at a time. The old one's webhook is removed at QuikPair
        // so the same messages are not delivered twice.
        if (($old = QuikpairConnection::current()) !== null) {
            ($this->disconnect)($old);
        }

        $connection = DB::transaction(fn (): QuikpairConnection => QuikpairConnection::query()->create([
            'api_key' => $granted['key'],
            'base_url' => rtrim($granted['base_url'] ?? (string) config('whatsapp.drivers.quikpair.base_url'), '/'),
            'abilities' => $granted['abilities'] ?? [],
            'allow_paid' => (bool) ($granted['allow_paid'] ?? false),
            'connected_by' => $userId,
        ]));

        ($this->sync)($connection);
        $this->registerWebhook($connection);
        $this->ensureOtpTemplate($connection);
        // The WhatsApp assistant's registration and questions forms. Meta
        // reviews them; until published the assistant uses the chat instead.
        $this->forms->all($connection);

        return $connection->refresh();
    }

    public function registerWebhook(QuikpairConnection $connection): void
    {
        $client = QuikpairClient::fromConfig($connection->api_key, $connection->base_url);
        $url = (string) (config('whatsapp.drivers.quikpair.webhook_url') ?: route('api.v1.webhooks.quikpair'));

        try {
            if ($connection->webhook_endpoint_id !== null) {
                $client->deleteWebhookEndpoint($connection->webhook_endpoint_id);
            }
        } catch (QuikpairException) {
            // Already gone at QuikPair - nothing to clean up.
        }

        try {
            $endpoint = $client->createWebhookEndpoint($url, (array) config('whatsapp.drivers.quikpair.webhook_events'));

            $connection->forceFill([
                'webhook_endpoint_id' => (string) $endpoint['id'],
                'webhook_secret' => (string) $endpoint['secret'],
                'webhook_error' => null,
            ])->save();
        } catch (QuikpairException $e) {
            $connection->forceFill([
                'webhook_endpoint_id' => null,
                'webhook_secret' => null,
                'webhook_error' => mb_substr("{$e->errorCode}: {$e->getMessage()}", 0, 250),
            ])->save();
        }
    }

    public function ensureOtpTemplate(QuikpairConnection $connection): void
    {
        $client = QuikpairClient::fromConfig($connection->api_key, $connection->base_url);
        $name = (string) config('whatsapp.drivers.quikpair.otp_template');
        $language = (string) config('whatsapp.drivers.quikpair.otp_template_language');

        try {
            // Reuse one that already exists - Meta will not take the same name twice.
            $existing = collect($client->templates())
                ->first(fn (array $t): bool => ($t['name'] ?? null) === $name && ($t['language'] ?? null) === $language);

            $template = $existing ?? $client->createTemplate([
                'name' => $name,
                'language' => $language,
                'category' => 'AUTHENTICATION',
                'components' => [
                    ['type' => 'BODY', 'add_security_recommendation' => true],
                    ['type' => 'FOOTER', 'code_expiration_minutes' => (int) config('quiz.phone_verification.expires_minutes')],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy code']]],
                ],
            ]);

            $connection->forceFill([
                'otp_template_name' => $name,
                'otp_template_language' => $language,
                'otp_template_status' => strtoupper((string) ($template['status'] ?? 'PENDING')),
                'otp_template_error' => null,
            ])->save();
        } catch (QuikpairException $e) {
            $connection->forceFill([
                'otp_template_name' => $name,
                'otp_template_language' => $language,
                'otp_template_status' => null,
                'otp_template_error' => mb_substr("{$e->errorCode}: {$e->getMessage()}", 0, 250),
            ])->save();
        }
    }
}
