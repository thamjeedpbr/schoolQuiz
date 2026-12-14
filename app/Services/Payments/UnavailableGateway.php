<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Exceptions\PaymentsUnavailableException;
use App\Support\Payments\GatewayOrder;

/**
 * The gateway on a server that is not local and has no Razorpay credentials.
 *
 * It takes no money and, more importantly, verifies nothing. The fake gateway
 * signs with a secret that is in this repository, so letting it stand in on a
 * real server would let anyone forge a "paid" callback or webhook and be given a
 * plan for free. Here every signature is refused and every checkout is turned
 * away with PAYMENTS_UNAVAILABLE before a payment row is written.
 */
final class UnavailableGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'unavailable';
    }

    public function publicKey(): ?string
    {
        return null;
    }

    /** @param array<string, string> $notes */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): GatewayOrder
    {
        throw new PaymentsUnavailableException;
    }

    public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature): bool
    {
        return false;
    }

    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        return false;
    }
}
