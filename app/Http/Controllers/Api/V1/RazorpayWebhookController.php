<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ApplyPayment;
use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Razorpay telling us what happened - the source of truth for every payment.
 *
 * Public by necessity and unauthenticated by design: the caller is Razorpay, not
 * a family, and there is no session to speak of. The signature IS the
 * authentication, checked against the RAW body - re-encoding the parsed JSON
 * would change the bytes and break every comparison.
 *
 * Always 200 on anything we have understood, including a payment we have already
 * applied. A gateway that gets an error retries for hours, and retrying a thing
 * that already worked is noise, not recovery.
 *
 * @group Subscriptions
 */
final class RazorpayWebhookController extends BaseController
{
    public function handle(Request $request, ApplyPayment $apply, PaymentGateway $gateway): JsonResponse
    {
        $raw = $request->getContent();
        $signature = (string) $request->header('X-Razorpay-Signature', '');

        if ($signature === '' || ! $gateway->verifyWebhookSignature($raw, $signature)) {
            // 400, not 200: an unsigned caller is not Razorpay, and it should not
            // be told that the endpoint exists in any useful way.
            return $this->fail('Bad signature.', 400, [], 'WEBHOOK_NOT_VERIFIED');
        }

        $event = (string) $request->input('event', '');
        /** @var array<string, mixed> $entity */
        $entity = $request->input('payload.payment.entity', []);
        $orderId = $entity['order_id'] ?? null;

        if (! is_string($orderId) || $orderId === '') {
            return $this->ok(null, 'Nothing to do.');
        }

        $payment = Payment::query()->where('gateway_order_id', $orderId)->first();

        if ($payment === null) {
            // An order we never created. Worth a line in the log - it means the
            // two systems disagree - but not an error the gateway can fix by
            // retrying.
            Log::warning('Razorpay webhook for an unknown order', ['order_id' => $orderId, 'event' => $event]);

            return $this->ok(null, 'Unknown order.');
        }

        match ($event) {
            // The two events that mean money moved. `order.paid` arrives for the
            // order, `payment.captured` for the payment; either is enough, and
            // ApplyPayment is idempotent so both arriving is fine.
            'payment.captured', 'order.paid' => $apply(
                $payment,
                isset($entity['id']) ? (string) $entity['id'] : null,
                $request->all(),
            ),

            'payment.failed' => $this->markFailed($payment, $request->all()),

            default => null,
        };

        return $this->ok(null, 'Handled.');
    }

    /** @param array<string, mixed> $payload */
    private function markFailed(Payment $payment, array $payload): void
    {
        // Never over a payment that went through - a failed retry after a
        // successful attempt must not take access away.
        if ($payment->status === PaymentStatus::Created) {
            $payment->forceFill(['status' => PaymentStatus::Failed, 'payload' => $payload])->save();
        }
    }
}
