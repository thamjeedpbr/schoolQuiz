<?php

declare(strict_types=1);

namespace App\Actions\Quikpair;

use App\Models\QuikpairConnection;
use App\Services\Quikpair\QuikpairClient;
use App\Services\Quikpair\QuikpairException;

/**
 * Re-reads the number's details, the WhatsApp forms' and the OTP template's
 * review status. The
 * `template.status` webhook usually keeps the latter current; this is the
 * panel's Refresh button.
 */
final class SyncQuikpairConnection
{
    public function __construct(private readonly SetUpWhatsappForms $forms) {}

    public function __invoke(QuikpairConnection $connection): void
    {
        $client = QuikpairClient::fromConfig($connection->api_key, $connection->base_url);

        try {
            $account = $client->account();

            $connection->forceFill([
                'phone_number_id' => isset($account['phone_number_id']) ? (string) $account['phone_number_id'] : null,
                'display_phone_number' => isset($account['display_phone_number']) ? (string) $account['display_phone_number'] : null,
                'verified_name' => isset($account['verified_name']) ? (string) $account['verified_name'] : null,
                'quality_rating' => isset($account['quality_rating']) ? (string) $account['quality_rating'] : null,
                'account_status' => isset($account['status']) ? (string) $account['status'] : null,
                'synced_at' => now(),
            ])->save();
        } catch (QuikpairException $e) {
            $connection->forceFill(['account_status' => $e->errorCode, 'synced_at' => now()])->save();
        }

        if (filled($connection->register_flow_id) || filled($connection->quiz_flow_id)) {
            $this->forms->refresh($connection);
        }

        if ($connection->otp_template_name === null) {
            return;
        }

        try {
            $template = collect($client->templates())->first(fn (array $t): bool => ($t['name'] ?? null) === $connection->otp_template_name
                && ($t['language'] ?? null) === $connection->otp_template_language);

            if ($template !== null) {
                $connection->forceFill(['otp_template_status' => strtoupper((string) ($template['status'] ?? ''))])->save();
            }
        } catch (QuikpairException) {
            // Keep the last known status.
        }
    }
}
