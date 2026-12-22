<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Grade;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\User;
use App\Services\Payments\FakeGateway;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Testing\TestResponse;

/**
 * Buying a subscription, end to end, with no gateway credentials.
 *
 * The fake gateway signs with a fixed secret rather than returning true, so
 * these tests exercise the real signature check - a stub that always verified
 * would not notice the day the scheme is wrong.
 */
beforeEach(function () {
    // One account is one student today (`max_students` = 1). These cover what
    // happens when that cap is lifted; OneStudentPerAccountTest covers the cap.
    config(['quiz.subscription.max_students' => null]);

    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    $grade = Grade::query()->where('number', 4)->firstOrFail();

    test()->postJson('/api/v1/auth/register', [
        'name' => 'Reshma',
        'student_name' => 'Ammu',
        'phone' => '9847000302',
        ...registrationFields(),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $grade->id,
    ])->assertCreated();

    $this->account = User::query()->where('phone', '9847000302')->firstOrFail();
    $this->yearly = PlanPrice::query()
        ->whereRelation('plan', 'code', 'FAMILY')
        ->where('period', 'yearly')
        ->firstOrFail();
});

/** Starts a checkout and returns the payment row it wrote. */
function startCheckout(PlanPrice $price, int $extra = 0): Payment
{
    test()->actingAs(test()->account)
        ->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $price->id,
            'extra_students' => $extra,
        ])
        ->assertOk()
        ->assertJsonPath('data.amount', $price->totalFor($extra))
        ->assertJsonPath('data.gateway', 'fake');

    return Payment::query()->latest('id')->firstOrFail();
}

describe('checkout', function () {
    it('reserves an order and records the attempt before anybody pays', function () {
        $payment = startCheckout($this->yearly);

        expect($payment->status)->toBe(PaymentStatus::Created)
            ->and($payment->gateway_order_id)->toStartWith('order_fake')
            ->and($payment->amount)->toBe($this->yearly->amount)
            ->and($payment->user_id)->toBe($this->account->id);
    });

    it('prices extra children into the order', function () {
        AppSettings::set(AppSettings::EXTRA_STUDENTS_ENABLED, true);

        $payment = startCheckout($this->yearly, 2);

        expect($payment->amount)->toBe($this->yearly->amount + ($this->yearly->extra_student_amount * 2))
            ->and($payment->extra_students)->toBe(2);
    });

    it('never sends the secret to the client', function () {
        $response = $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $this->yearly->id]);

        expect($response->json('data.key'))->toBe('fake_key')
            ->and(array_keys($response->json('data')))
            ->toBe(['payment_id', 'order_id', 'amount', 'currency', 'gateway', 'key']);
    });

    it('refuses to sell the free trial', function () {
        $trial = Plan::query()->where('code', 'TRIAL')->firstOrFail();
        $price = PlanPrice::query()->create([
            'plan_id' => $trial->id,
            'period' => 'monthly',
            'amount' => 0,
            'extra_student_amount' => 0,
            'currency' => 'INR',
            'is_active' => true,
        ]);

        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $price->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PLAN_NOT_PURCHASABLE');
    });

    it('still sells a paid plan that carries trial days', function () {
        // Trial days say how long the trial lasts on the default plan. They
        // used to mark the whole plan "not for sale".
        $this->yearly->plan()->update(['trial_days' => 7]);

        startCheckout($this->yearly);
    });

    it('refuses a price of nothing', function () {
        $this->yearly->update(['amount' => 0]);

        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $this->yearly->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PLAN_NOT_PURCHASABLE');
    });

    it('refuses a price whose plan has been switched off', function () {
        $this->yearly->plan()->update(['is_active' => false]);

        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $this->yearly->id])
            ->assertNotFound();
    });

    it('is refused to a guest', function () {
        $this->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $this->yearly->id])
            ->assertUnauthorized();
    });
});

describe('confirming a payment', function () {
    it('activates the plan when the signature checks out', function () {
        $payment = startCheckout($this->yearly);

        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/confirm', [
                'razorpay_order_id' => $payment->gateway_order_id,
                'razorpay_payment_id' => 'pay_test1',
                'razorpay_signature' => FakeGateway::sign($payment->gateway_order_id.'|pay_test1'),
            ])
            ->assertOk()
            ->assertJsonPath('data.is_entitled', true)
            ->assertJsonPath('data.plan.code', 'FAMILY');

        $subscription = $this->account->fresh()->subscription;

        expect($subscription->status)->toBe(SubscriptionStatus::Active)
            ->and($subscription->plan_price_id)->toBe($this->yearly->id)
            ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
            ->and($payment->fresh()->gateway_payment_id)->toBe('pay_test1');
    });

    it('refuses a forged signature and records the attempt', function () {
        $payment = startCheckout($this->yearly);

        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/confirm', [
                'razorpay_order_id' => $payment->gateway_order_id,
                'razorpay_payment_id' => 'pay_test1',
                'razorpay_signature' => 'not-the-signature',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PAYMENT_NOT_VERIFIED');

        expect($payment->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($this->account->fresh()->subscription->plan->code)->toBe('TRIAL');
    });

    it('will not confirm somebody else\'s order', function () {
        $payment = startCheckout($this->yearly);

        $other = User::factory()->create();
        $other->assignRole('student');

        $this->actingAs($other)
            ->postJson('/api/v1/subscription/confirm', [
                'razorpay_order_id' => $payment->gateway_order_id,
                'razorpay_payment_id' => 'pay_test1',
                'razorpay_signature' => FakeGateway::sign($payment->gateway_order_id.'|pay_test1'),
            ])
            ->assertNotFound();
    });

    /**
     * The browser's callback and the webhook both report the same payment, and
     * routinely within a second of each other. Two cycles for one payment would
     * be somebody getting a free year.
     */
    it('grants one cycle even when the callback and the webhook both arrive', function () {
        $payment = startCheckout($this->yearly);
        $signature = FakeGateway::sign($payment->gateway_order_id.'|pay_test1');

        $this->actingAs($this->account)->postJson('/api/v1/subscription/confirm', [
            'razorpay_order_id' => $payment->gateway_order_id,
            'razorpay_payment_id' => 'pay_test1',
            'razorpay_signature' => $signature,
        ])->assertOk();

        $endsAfterFirst = $this->account->fresh()->subscription->ends_at;

        postWebhook('payment.captured', $payment->gateway_order_id)->assertOk();

        expect($this->account->fresh()->subscription->ends_at->toDateTimeString())
            ->toBe($endsAfterFirst->toDateTimeString())
            ->and(Payment::query()->where('status', PaymentStatus::Paid)->count())->toBe(1);
    });

    it('adds a renewal to the end of what is left, not to today', function () {
        $subscription = $this->account->subscription;
        $subscription->forceFill(['ends_at' => now()->addDays(30)])->save();

        $payment = startCheckout($this->yearly);

        $this->actingAs($this->account)->postJson('/api/v1/subscription/confirm', [
            'razorpay_order_id' => $payment->gateway_order_id,
            'razorpay_payment_id' => 'pay_test1',
            'razorpay_signature' => FakeGateway::sign($payment->gateway_order_id.'|pay_test1'),
        ])->assertOk();

        // 30 days left plus a year, not a year from today.
        expect($this->account->fresh()->subscription->ends_at->toDateString())
            ->toBe(now()->addDays(30)->addYear()->toDateString());
    });
});

/** Posts a signed webhook body, the way Razorpay would. */
function postWebhook(string $event, string $orderId, string $paymentId = 'pay_test1'): TestResponse
{
    $body = json_encode([
        'event' => $event,
        'payload' => ['payment' => ['entity' => ['id' => $paymentId, 'order_id' => $orderId]]],
    ], JSON_THROW_ON_ERROR);

    return test()->call(
        'POST',
        '/api/v1/webhooks/razorpay',
        [],
        [],
        [],
        ['HTTP_X_RAZORPAY_SIGNATURE' => FakeGateway::sign($body), 'CONTENT_TYPE' => 'application/json'],
        $body,
    );
}

describe('the webhook', function () {
    it('activates the plan from Razorpay\'s own report', function () {
        $payment = startCheckout($this->yearly);

        postWebhook('payment.captured', $payment->gateway_order_id)->assertOk();

        expect($this->account->fresh()->subscription->status)->toBe(SubscriptionStatus::Active)
            ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
    });

    it('refuses a body that is not signed', function () {
        $payment = startCheckout($this->yearly);

        $this->postJson('/api/v1/webhooks/razorpay', [
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'x', 'order_id' => $payment->gateway_order_id]]],
        ])->assertStatus(400)->assertJsonPath('error_code', 'WEBHOOK_NOT_VERIFIED');

        expect($payment->fresh()->status)->toBe(PaymentStatus::Created)
            ->and($this->account->fresh()->subscription->plan->code)->toBe('TRIAL');
    });

    it('records a failure without touching access', function () {
        $payment = startCheckout($this->yearly);

        postWebhook('payment.failed', $payment->gateway_order_id)->assertOk();

        expect($payment->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($this->account->fresh()->subscription->plan->code)->toBe('TRIAL');
    });

    it('answers an order it has never heard of without failing', function () {
        postWebhook('payment.captured', 'order_not_ours')->assertOk();
    });
});

describe('the expiry sweep', function () {
    it('marks a window that has closed', function () {
        $subscription = $this->account->subscription;
        $subscription->forceFill(['ends_at' => now()->subDay()])->save();

        $this->artisan('subscriptions:expire')->assertSuccessful();

        expect($this->account->fresh()->subscription->status)->toBe(SubscriptionStatus::Expired);
    });

    it('leaves a live subscription alone', function () {
        $this->artisan('subscriptions:expire')->assertSuccessful();

        expect($this->account->fresh()->subscription->status)->toBe(SubscriptionStatus::Trialing);
    });
});

describe('trial days on the plan list', function () {
    it('lists a paid plan with trial days as for sale, and the trial plan as given', function () {
        Plan::query()->where('code', 'FAMILY')->update(['trial_days' => 7]);

        $plans = collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->keyBy('code');

        // Both apps hide `is_trial` plans from the list a family buys from.
        expect($plans['FAMILY']['is_trial'])->toBeFalse()
            ->and($plans['FAMILY']['trial_days'])->toBe(7)
            ->and($plans['TRIAL']['is_trial'])->toBeTrue();
    });

    it('starts a new account on the default plan\'s trial length', function () {
        Plan::query()->where('code', 'TRIAL')->update(['trial_days' => 14]);

        expect(Plan::trialLength())->toBe(14);

        Plan::query()->where('code', 'TRIAL')->update(['trial_days' => 0]);

        expect(Plan::trialLength())->toBe((int) config('quiz.subscription.trial_days'));
    });
});
