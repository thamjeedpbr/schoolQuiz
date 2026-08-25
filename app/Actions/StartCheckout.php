<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PlanPrice;
use App\Models\User;
use App\Support\CurrentSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reserving an order before sending a family to the gateway.
 *
 * The `created` payment row is written FIRST, and it is written whether or not
 * the family goes on to pay. That is the point of an append-only ledger: an
 * abandoned checkout is a row saying so, not a gap that has to be inferred from
 * the gateway's records later.
 *
 * What they are charged is snapshotted here, from the price row as it stands at
 * this moment. A price change tomorrow never rewrites what somebody was quoted
 * today.
 */
final readonly class StartCheckout
{
    public function __construct(private PaymentGateway $gateway) {}

    public function __invoke(User $account, PlanPrice $price, int $extraStudents = 0): Payment
    {
        $extraStudents = max(0, $extraStudents);
        $amount = $price->totalFor($extraStudents);

        return DB::transaction(function () use ($account, $price, $extraStudents, $amount): Payment {
            $payment = Payment::query()->create([
                'user_id' => $account->id,
                'subscription_id' => CurrentSubscription::forAccount($account)?->id,
                'gateway' => $this->gateway->name(),
                // Filled in a moment. The column is unique, so a placeholder has
                // to be unique too.
                'gateway_order_id' => 'pending_'.Str::ulid()->toBase32(),
                'amount' => $amount,
                'currency' => $price->currency ?? config('quiz.subscription.currency'),
                'status' => PaymentStatus::Created,
                'plan_price_id' => $price->id,
                'extra_students' => $extraStudents,
            ]);

            $order = $this->gateway->createOrder(
                amountPaise: $amount,
                currency: (string) $payment->currency,
                // Our reference, in their ledger. `payment_{id}` is enough to
                // find the row from a refund three months later.
                receipt: 'payment_'.$payment->id,
                notes: [
                    'account_id' => (string) $account->id,
                    'plan_price_id' => (string) $price->id,
                    'extra_students' => (string) $extraStudents,
                ],
            );

            $payment->forceFill(['gateway_order_id' => $order->id])->save();

            return $payment;
        });
    }
}
