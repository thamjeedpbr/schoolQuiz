<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Which gateway this server takes money through.
 *
 * - Razorpay, when both key and secret are set. Half a configuration is treated
 *   as none: it would otherwise fail in front of a parent mid-payment.
 * - The fake gateway, only on a local or testing environment. Its secret is in
 *   the source, so anywhere else it would accept forged payments.
 * - Otherwise payments are off: nothing is charged and nothing verifies.
 */
final class GatewayResolver
{
    /** Environments where the fake gateway, and its public secret, are acceptable. */
    private const FAKE_ALLOWED = ['local', 'testing'];

    public static function resolve(string $environment, mixed $key, mixed $secret, mixed $webhookSecret): PaymentGateway
    {
        if (is_string($key) && $key !== '' && is_string($secret) && $secret !== '') {
            return new RazorpayGateway($key, $secret, is_string($webhookSecret) && $webhookSecret !== '' ? $webhookSecret : null);
        }

        if (in_array($environment, self::FAKE_ALLOWED, true)) {
            return new FakeGateway;
        }

        // Once an hour per server, not on every request that touches payments:
        // a deliberately keyless server (staging, a demo) must not bury real
        // errors under this one.
        if (Cache::add('payments.unavailable-logged', true, now()->addHour())) {
            Log::error('Razorpay is not configured; online payment is switched off.', ['environment' => $environment]);
        }

        return new UnavailableGateway;
    }
}
