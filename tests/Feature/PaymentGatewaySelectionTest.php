<?php

declare(strict_types=1);

use App\Contracts\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Grade;
use App\Models\Payment;
use App\Models\PlanPrice;
use App\Models\User;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\GatewayResolver;
use App\Services\Payments\RazorpayGateway;
use App\Services\Payments\UnavailableGateway;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * The fake gateway signs with a secret that is in this repository. On a real
 * server it would let anyone forge a paid callback, so a server without Razorpay
 * credentials must take no payments at all rather than fall back to it.
 */
describe('choosing a gateway', function () {
    it('never hands out the fake gateway outside local and testing', function (string $env) {
        expect(GatewayResolver::resolve($env, null, null, null))->toBeInstanceOf(UnavailableGateway::class)
            ->and(GatewayResolver::resolve($env, '', '', ''))->toBeInstanceOf(UnavailableGateway::class);
    })->with(['production', 'staging', 'anything-else']);

    it('treats half a configuration as none', function () {
        expect(GatewayResolver::resolve('production', 'rzp_live_key', null, null))->toBeInstanceOf(UnavailableGateway::class)
            ->and(GatewayResolver::resolve('production', null, 'secret', null))->toBeInstanceOf(UnavailableGateway::class);
    });

    it('uses the fake gateway on local and testing without credentials', function (string $env) {
        expect(GatewayResolver::resolve($env, null, null, null))->toBeInstanceOf(FakeGateway::class);
    })->with(['local', 'testing']);

    it('uses Razorpay wherever it is configured', function (string $env) {
        expect(GatewayResolver::resolve($env, 'rzp_key', 'rzp_secret', 'hook_secret'))->toBeInstanceOf(RazorpayGateway::class);
    })->with(['production', 'local']);
});

describe('with payments switched off', function () {
    beforeEach(function () {
        $this->seed(RoleSeeder::class);
        $this->seed(TaxonomySeeder::class);
        $this->seed(ExamCategorySeeder::class);
        $this->seed(PlanSeeder::class);

        $grade = Grade::query()->where('number', 4)->firstOrFail();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Reshma',
            'student_name' => 'Ammu',
            'phone' => '9847000301',
            ...registrationFields(),
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'grade_id' => $grade->id,
        ])->assertCreated();

        $this->account = User::query()->where('phone', '9847000301')->firstOrFail();
        $this->yearly = PlanPrice::query()
            ->whereRelation('plan', 'code', 'FAMILY')
            ->where('period', 'yearly')
            ->firstOrFail();

        $this->app->instance(PaymentGateway::class, new UnavailableGateway);
    });

    it('refuses checkout without writing a payment', function () {
        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $this->yearly->id])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', 'PAYMENTS_UNAVAILABLE');

        expect(Payment::query()->count())->toBe(0);
    });

    it('refuses a confirmation signed with the fake secret, as unavailable', function () {
        $payment = Payment::query()->create([
            'user_id' => $this->account->id,
            'gateway' => 'fake',
            'gateway_order_id' => 'order_fake1',
            'amount' => $this->yearly->amount,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
            'plan_price_id' => $this->yearly->id,
            'extra_students' => 0,
        ]);

        $this->actingAs($this->account)
            ->postJson('/api/v1/subscription/confirm', [
                'razorpay_order_id' => 'order_fake1',
                'razorpay_payment_id' => 'pay_forged',
                'razorpay_signature' => FakeGateway::sign('order_fake1|pay_forged'),
            ])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'PAYMENTS_UNAVAILABLE');

        // Left as it was: the family may have paid, and the webhook settles it.
        expect($payment->fresh()->status)->toBe(PaymentStatus::Created)
            ->and($this->account->fresh()->subscription->status)->toBe(SubscriptionStatus::Trialing);
    });

    it('refuses a webhook signed with the fake secret', function () {
        $body = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_forged', 'order_id' => 'order_fake1']]],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => FakeGateway::sign($body),
        ], $body)
            ->assertStatus(400)
            ->assertJsonPath('error_code', 'WEBHOOK_NOT_VERIFIED');
    });
});
