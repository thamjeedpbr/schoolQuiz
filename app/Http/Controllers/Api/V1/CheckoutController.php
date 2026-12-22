<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ApplyPayment;
use App\Actions\StartCheckout;
use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Http\Resources\PlanResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Payment;
use App\Models\PlanPrice;
use App\Support\AppSettings;
use App\Support\CurrentStudent;
use App\Support\CurrentSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buying a subscription.
 *
 * Two steps, because that is what a hosted checkout is: we reserve an order and
 * hand the family its id, their browser pays Razorpay directly, and their
 * browser tells us it went through.
 *
 * That last report is NOT trusted on its own. It is signed, and the signature is
 * checked - which proves the browser was handed a genuine payment id - but the
 * webhook is the source of truth, and both paths run the same idempotent
 * `ApplyPayment`. Verifying here as well is what lets the screen say "you are
 * subscribed" immediately instead of spinning until a webhook lands.
 *
 * @group Subscriptions
 */
final class CheckoutController extends BaseController
{
    /**
     * Reserve an order for a plan price.
     *
     * Returns everything the client needs to open the gateway's checkout, and
     * nothing it does not - no secret ever leaves the server.
     */
    public function store(Request $request, StartCheckout $start, PaymentGateway $gateway): JsonResponse
    {
        $validated = $request->validate([
            'plan_price_id' => ['required', 'integer', 'exists:plan_prices,id'],
            // Which child this buys for, from an account-level token. A child's
            // own token buys for that child.
            'student_id' => ['nullable', 'integer'],
            // Children beyond what the plan includes, priced per cycle.
            'extra_students' => ['nullable', 'integer', 'min:0', 'max:20'],
        ]);

        // Both switches: a plan whose Active box is unticked has stopped
        // selling, whatever its prices still say.
        $price = PlanPrice::query()
            ->where('is_active', true)
            ->whereHas('plan', fn ($plan) => $plan->where('is_active', true))
            ->with('plan')
            ->findOrFail($validated['plan_price_id']);

        // Nothing free is for sale: the FREE plan, or a zero price (a trial
        // plan somebody priced at nothing). Trial days alone do not decide it -
        // a paid plan may carry a trial and must still be buyable.
        if ($price->amount <= 0 || $price->plan?->isFree() === true) {
            return $this->fail('That plan cannot be bought.', 422, [], 'PLAN_NOT_PURCHASABLE');
        }

        $student = CurrentStudent::forAccountRequest($request);

        if ($student === null) {
            return $this->fail('Add a student before choosing a plan.', 422, [], 'NO_STUDENT_SELECTED');
        }

        // Plans are sold per exam category: a USS plan bought for an LSS child
        // would be paid for and never used.
        if ($price->plan !== null && ! $price->plan->isFor($student->exam_category_id)) {
            return $this->fail(
                "That plan is not for {$student->name}'s exam category.",
                422,
                [],
                'PLAN_NOT_FOR_CATEGORY',
            );
        }

        $extraStudents = (int) ($validated['extra_students'] ?? 0);

        // Switched off under System -> Settings: refused rather than silently
        // dropped, so a family is never charged for less than they asked for.
        if ($extraStudents > 0 && ! AppSettings::extraStudentsEnabled()) {
            return $this->fail('Extra children cannot be added to a plan.', 422, [], 'EXTRA_STUDENTS_UNAVAILABLE');
        }

        $payment = $start(
            $request->user(),
            $student,
            $price,
            $extraStudents,
        );

        return $this->ok([
            'payment_id' => $payment->id,
            'order_id' => $payment->gateway_order_id,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'gateway' => $payment->gateway,
            'student_id' => $payment->student_id,
            'key' => $gateway->publicKey(),
        ]);
    }

    /**
     * The browser reporting a successful payment.
     *
     * Refused unless the signature checks out. A family that pays and then has
     * this refused is not left stranded: the webhook applies the same payment a
     * moment later, from Razorpay's own report.
     */
    public function confirm(Request $request, ApplyPayment $apply, PaymentGateway $gateway): JsonResponse
    {
        $validated = $request->validate([
            'razorpay_order_id' => ['required', 'string', 'max:100'],
            'razorpay_payment_id' => ['required', 'string', 'max:100'],
            'razorpay_signature' => ['required', 'string', 'max:255'],
        ]);

        $payment = Payment::query()
            // Their own payment, not one they guessed the order id of.
            ->where('user_id', $request->user()->id)
            ->where('gateway_order_id', $validated['razorpay_order_id'])
            ->firstOrFail();

        $verified = $gateway->verifyCheckoutSignature(
            $validated['razorpay_order_id'],
            $validated['razorpay_payment_id'],
            $validated['razorpay_signature'],
        );

        if (! $verified) {
            // Recorded, not silently dropped: a signature that does not match is
            // either a bug or an attempt, and both are worth being able to find.
            if ($payment->status === PaymentStatus::Created) {
                $payment->forceFill(['status' => PaymentStatus::Failed])->save();
            }

            return $this->fail('We could not verify that payment.', 422, [], 'PAYMENT_NOT_VERIFIED');
        }

        $subscription = $apply($payment, $validated['razorpay_payment_id'], $request->all());

        $account = $request->user();

        return $this->ok(
            new SubscriptionResource(
                $subscription->load(['plan', 'price', 'student', 'examCategory']),
                $account->students()->count(),
                CurrentSubscription::slotsFor($account),
            ),
            'Thank you — your plan is active.',
        );
    }

    /** What a family has paid, newest first. Their own rows only. */
    public function payments(Request $request): JsonResponse
    {
        $payments = Payment::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Refunded])
            ->with(['price.plan', 'student'])
            ->latest('id')
            ->limit(24)
            ->get();

        $rows = [];

        foreach ($payments as $payment) {
            $rows[] = [
                'id' => $payment->id,
                'amount_display' => PlanResource::rupees($payment->amount),
                'status' => $payment->status->value,
                'status_label' => $payment->status->label(),
                'plan_name' => $payment->price?->plan?->translate('name'),
                'student_id' => $payment->student_id,
                'student_name' => $payment->student?->name,
                'period_label' => $payment->price?->period->label(),
                'paid_at' => $payment->paid_at?->toIso8601String(),
            ];
        }

        return $this->ok($rows);
    }
}
