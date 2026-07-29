<?php

declare(strict_types=1);

use App\Enums\BillingPeriod;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscriptions belong to the ACCOUNT, not to a child. A family buys access once
 * and their children study under it - the only shape that fits an account which
 * already holds several students.
 *
 * Every money column is an unsigned integer of PAISE. No floats, no decimals: a
 * price is 19900, not 199.00. Rupees exist only in the presentation layer.
 *
 * See docs/subscriptions.md for the design and the decisions behind it.
 */
return new class extends Migration
{
    public function up(): void
    {
        // What can be bought. Rows, not code - the same rule that governs exam
        // categories, so a price change or a festival offer needs no deploy.
        Schema::create('plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->json('name');
            $table->json('description')->nullable();

            $table->unsignedTinyInteger('included_students')->default(2);
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->boolean('includes_premium')->default(false);

            // The plan a brand-new account lands on. Exactly one should have it.
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'order']);
        });

        // The same plan at three cadences.
        Schema::create('plan_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->enum('period', BillingPeriod::values());

            $table->unsignedInteger('amount');
            $table->unsignedInteger('extra_student_amount')->default(0);
            $table->char('currency', 3)->default('INR');

            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['plan_id', 'period']);
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Nullable: a backfilled subscription from before plans existed names
            // no plan, and recording the entitlement matters more than the label.
            $table->foreignId('plan_id')->nullable()->constrained()->nullOnDelete();
            // Null for a trial: it bought nothing.
            $table->foreignId('plan_price_id')->nullable()->constrained()->nullOnDelete();

            $table->enum('status', SubscriptionStatus::values())->default('trialing');

            // Copied from the plan, never read through it. Raising a plan's
            // included count later must not silently change what an existing
            // subscriber already paid for - in either direction.
            $table->unsignedTinyInteger('included_students')->default(2);
            $table->unsignedTinyInteger('extra_students')->default(0);

            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->boolean('auto_renew')->default(true);
            $table->timestamps();

            $table->index(['user_id', 'status']);
            // The nightly expiry sweep.
            $table->index(['status', 'ends_at']);
        });

        // Append-only, like question_responses. A failed payment is a row.
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();

            $table->string('gateway', 30);
            $table->string('gateway_order_id', 100)->nullable()->unique();
            $table->string('gateway_payment_id', 100)->nullable()->unique();

            $table->unsignedInteger('amount');
            $table->char('currency', 3)->default('INR');
            $table->enum('status', PaymentStatus::values())->default('created');

            // What was being bought, so a renewal can be rebuilt from the record.
            $table->foreignId('plan_price_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('extra_students')->default(0);

            $table->timestamp('paid_at')->nullable();
            // The gateway's own response, kept verbatim for reconciliation.
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plan_prices');
        Schema::dropIfExists('plans');
    }
};
