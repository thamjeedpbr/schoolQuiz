<?php

declare(strict_types=1);

namespace App\Actions\Quikpair;

use App\Models\QuikpairConnection;
use App\Services\Quikpair\QuikpairClient;
use App\Services\Quikpair\QuikpairException;

/**
 * Forgets the connection here and removes our webhook endpoint at QuikPair.
 *
 * QuikPair's API cannot revoke its own key, so the panel tells the admin to
 * revoke it under WhatsApp -> API & Webhooks; until then it is a live key that
 * this app no longer holds.
 */
final class DisconnectQuikpair
{
    public function __invoke(QuikpairConnection $connection): void
    {
        if ($connection->webhook_endpoint_id !== null) {
            try {
                QuikpairClient::fromConfig($connection->api_key, $connection->base_url)
                    ->deleteWebhookEndpoint($connection->webhook_endpoint_id);
            } catch (QuikpairException) {
                // Gone already, or the key was revoked first - either way not ours to fix.
            }
        }

        $connection->delete();
    }
}
