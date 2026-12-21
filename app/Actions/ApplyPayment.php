<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\WhatsappAssistant\WhatsappAssistant;
use App\Support\AfterResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A payment that succeeded, turned into access.
 *
 * IDEMPOTENT, and that is the whole design. Two things report a successful
 * payment - the browser's own callback and the webhook - and they routinely
 * arrive within a second of each other, in either order. Applying twice would
 * hand out two cycles for one payment, so the first one to arrive marks the row
 * `paid` inside a locking transaction and the second one finds it already done
 * and stops.
 *
 * Extension, not replacement: a family who renews eleven months into a year does
 * not lose the month they have left. The new cycle starts at whichever is later,
 * today or the day their access currently ends.
 */
final readonly class ApplyPayment
{
    public function __construct(private GrantSubscription $grant) {}

    /** @param array<string, mixed> $payload The gateway's own response, kept verbatim. */
    public function __invoke(Payment $payment, ?string $gatewayPaymentId = null, array $payload = []): Subscription
    {
        return DB::transaction(function () use ($payment, $gatewayPaymentId, $payload): Subscription {
            // Locked for the length of the transaction, so the callback and the
            // webhook cannot both read "created" and both apply.
            $fresh = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $account = $fresh->account()->firstOrFail();

            if ($fresh->status === PaymentStatus::Paid) {
                return $account->subscription()->firstOrFail();
            }

            $price = $fresh->price()->with('plan')->firstOrFail();
            $current = $account->subscription()->first();

            // The month they have left is theirs; the new cycle goes on the end.
            $from = $current !== null && $current->ends_at->isFuture()
                ? $current->ends_at
                : CarbonImmutable::now();

            $subscription = ($this->grant)($account, [
                'plan_id' => $price->plan_id,
                'plan_price_id' => $price->id,
                'status' => SubscriptionStatus::Active->value,
                'extra_students' => $fresh->extra_students,
                'ends_at' => $price->period->endsAfter($from)->toDateTimeString(),
                'reason' => 'Paid online — '.($gatewayPaymentId ?? $fresh->gateway_order_id),
            ]);

            $fresh->forceFill([
                'status' => PaymentStatus::Paid,
                'gateway_payment_id' => $gatewayPaymentId,
                'subscription_id' => $subscription->id,
                'paid_at' => CarbonImmutable::now(),
                'payload' => $payload === [] ? $fresh->payload : $payload,
            ])->save();

            // Once, on the payment that changed something - and only after the
            // commit, so a rollback never thanks anybody for money we did not keep.
            DB::afterCommit(static fn () => AfterResponse::run(
                static fn () => app(WhatsappAssistant::class)->paymentReceived($subscription),
            ));

            return $subscription;
        });
    }
}
