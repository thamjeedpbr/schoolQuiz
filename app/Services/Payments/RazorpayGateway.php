<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Support\Payments\GatewayOrder;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Razorpay, over their REST API.
 *
 * Deliberately no SDK. Everything this app needs from Razorpay is one POST to
 * create an order and two HMAC checks, and a dependency that ships its own HTTP
 * client is a poor trade for that - it would also make the whole flow harder to
 * fake in a test than the interface above it already makes it.
 *
 * The secret signs and verifies; it never leaves the server. The client is given
 * `publicKey()` and an order id, which is all Razorpay's checkout needs.
 */
final readonly class RazorpayGateway implements PaymentGateway
{
    private const BASE = 'https://api.razorpay.com/v1';

    public function __construct(
        private string $key,
        private string $secret,
        private ?string $webhookSecret,
    ) {}

    public function name(): string
    {
        return 'razorpay';
    }

    public function publicKey(): string
    {
        return $this->key;
    }

    /** @param array<string, string> $notes */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): GatewayOrder
    {
        $response = Http::withBasicAuth($this->key, $this->secret)
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post(self::BASE.'/orders', [
                'amount' => $amountPaise,
                'currency' => $currency,
                // Ours, and unique - it is what makes a retry the same order
                // rather than a second one, and what reconciles their ledger
                // against ours.
                'receipt' => $receipt,
                'notes' => $notes,
                // No auto-capture guessing: capture on the payment we verify.
                'payment_capture' => 1,
            ]);

        if ($response->failed()) {
            // The gateway's own message, not ours - "BAD_REQUEST_ERROR: amount
            // must be at least 100" is worth seeing in a log.
            throw new RuntimeException(
                'Razorpay refused the order: '.($response->json('error.description') ?? $response->status()),
            );
        }

        return new GatewayOrder(
            id: (string) $response->json('id'),
            amount: (int) $response->json('amount'),
            currency: (string) $response->json('currency'),
        );
    }

    public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature): bool
    {
        // Razorpay's documented scheme: HMAC-SHA256 of "order_id|payment_id"
        // with the API secret as the key.
        return hash_equals(
            hash_hmac('sha256', $orderId.'|'.$paymentId, $this->secret),
            $signature,
        );
    }

    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        // A different secret from the API one, set on the webhook in their
        // dashboard. Without it configured, no webhook is trusted - refusing is
        // the only safe answer, because the endpoint grants subscriptions.
        if ($this->webhookSecret === null || $this->webhookSecret === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $payload, $this->webhookSecret), $signature);
    }
}
