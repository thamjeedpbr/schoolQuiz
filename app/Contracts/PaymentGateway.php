<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Payments\GatewayOrder;

/**
 * Taking money, behind one interface.
 *
 * Everything above this line - checkout, the webhook, what a paid subscription
 * becomes - is written against these four methods and knows nothing about
 * Razorpay. That is what lets the whole flow be tested without credentials, and
 * what would make a second gateway a new class rather than a new code path.
 *
 * Amounts are always integer PAISE. No floats touch money anywhere in this app.
 */
interface PaymentGateway
{
    /** The name recorded on the payment row - 'razorpay', 'fake'. */
    public function name(): string;

    /** The public key the client needs to open the checkout. Never the secret. */
    public function publicKey(): ?string;

    /**
     * Reserve an order with the gateway. `$receipt` is our own reference and is
     * what ties their record to ours when somebody reconciles the two.
     *
     * @param  array<string, string>  $notes
     */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): GatewayOrder;

    /**
     * Did the client's success callback really come from the gateway?
     *
     * This is the *cheap* check - it proves the browser was handed a genuine
     * payment id, and it is what lets the app show "you are subscribed" without
     * waiting. It is NOT the source of truth: the webhook is.
     */
    public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature): bool;

    /** Did this webhook body really come from the gateway? */
    public function verifyWebhookSignature(string $payload, string $signature): bool;
}
