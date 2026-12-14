<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Support\Payments\GatewayOrder;

/**
 * The gateway used when Razorpay is not configured - every test, and any local
 * machine without credentials.
 *
 * It creates orders that look real enough for the whole flow to be exercised,
 * and it signs with a fixed local secret so signature verification is a real
 * check rather than a stub that returns true. A test that always verifies would
 * not notice the day the signature scheme is wrong.
 *
 * It is only ever selected on a local or testing environment (GatewayResolver).
 * SECRET is public, so anywhere else it would accept forged payments; a real
 * server without credentials gets UnavailableGateway instead.
 */
final class FakeGateway implements PaymentGateway
{
    public const SECRET = 'fake-secret';

    /** Incremented so two orders in one test are not the same order. */
    private int $sequence = 0;

    public function name(): string
    {
        return 'fake';
    }

    public function publicKey(): string
    {
        return 'fake_key';
    }

    /** @param array<string, string> $notes */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): GatewayOrder
    {
        $this->sequence++;

        return new GatewayOrder("order_fake{$this->sequence}", $amountPaise, $currency);
    }

    public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature): bool
    {
        return hash_equals(self::sign($orderId.'|'.$paymentId), $signature);
    }

    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        return hash_equals(self::sign($payload), $signature);
    }

    /** What a test signs with to produce a valid callback. */
    public static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, self::SECRET);
    }
}
