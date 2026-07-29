<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SubscriptionEventType;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Puts a new account on the free trial.
 *
 * The trial is an ordinary subscription row rather than a flag, so everything
 * downstream - slots, the daily allowance, premium access - asks one object one
 * question instead of branching on whether a family has ever paid.
 *
 * Idempotent: an account that already has a subscription keeps it. Registration
 * is retried more often than anyone expects.
 */
final class StartTrial
{
    public function __invoke(User $account): Subscription
    {
        $existing = $account->subscription()->first();

        if ($existing !== null) {
            return $existing;
        }

        $plan = Plan::default();
        $now = CarbonImmutable::now();

        // Config is the fallback, not the source: the plan row decides, so the
        // trial length can be changed by an admin without a deploy.
        $days = $plan?->trial_days ?: (int) config('quiz.subscription.trial_days');
        $slots = $plan?->included_students ?: (int) config('quiz.subscription.included_students');
        $endsAt = $now->addDays($days);

        $subscription = Subscription::query()->create([
            'user_id' => $account->id,
            'plan_id' => $plan?->id,
            'plan_price_id' => null,
            'status' => SubscriptionStatus::Trialing,
            'included_students' => $slots,
            'extra_students' => 0,
            'starts_at' => $now,
            'ends_at' => $endsAt,
            'trial_ends_at' => $endsAt,
            // Nothing to renew - there is no price and no payment method.
            'auto_renew' => false,
        ]);

        SubscriptionEvent::query()->create([
            'subscription_id' => $subscription->id,
            'user_id' => $account->id,
            'type' => SubscriptionEventType::TrialStarted,
            'summary' => "Free trial started, {$days} days, {$slots} students.",
            // Null performer: the system did this, not a person.
            'performed_by' => null,
            'performed_by_name' => null,
        ]);

        return $subscription;
    }
}
