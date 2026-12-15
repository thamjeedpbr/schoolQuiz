<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Feature;
use App\Exceptions\FeatureLockedException;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Resolves the account's subscription for a request.
 *
 * Mirrors CurrentStudent deliberately: one place that answers "what may this
 * caller do", rather than every endpoint loading a relation and guessing.
 *
 * An account with no subscription row at all - one created before subscriptions
 * existed, or by a seeder that skipped the trial - is treated as LAPSED, not as
 * unlimited. Absent entitlement is never full entitlement.
 */
final class CurrentSubscription
{
    public static function tryFrom(Request $request): ?Subscription
    {
        $user = $request->user();

        return $user instanceof User ? self::forAccount($user) : null;
    }

    public static function forAccount(User $account): ?Subscription
    {
        return $account->relationLoaded('subscription')
            ? $account->subscription
            : $account->subscription()->with('plan')->first();
    }

    /** How many children this account may keep active. */
    public static function slotsFor(User $account): int
    {
        return self::forAccount($account)?->studentSlots()
            ?? self::capSlots((int) config('quiz.subscription.included_students'));
    }

    /** A plan's slots, held to `quiz.subscription.max_students` when that is set. */
    public static function capSlots(int $slots): int
    {
        $max = config('quiz.subscription.max_students');

        return $max === null ? $slots : min($slots, (int) $max);
    }

    /**
     * The daily answer allowance: null for unlimited, an integer for a lapsed
     * account. No subscription means lapsed.
     */
    public static function dailyLimitFor(User $account): ?int
    {
        $subscription = self::forAccount($account);

        return $subscription === null
            ? (int) config('quiz.subscription.lapsed_daily_limit')
            : $subscription->dailyAnswerLimit();
    }

    public static function allowsPremium(User $account): bool
    {
        return self::allows($account, Feature::PremiumQuestions);
    }

    /**
     * Every feature this account may use right now.
     *
     * An entitled account gets its plan's features - and the free ones too, so
     * a paid plan can never offer less than paying nothing. Anyone else, lapsed
     * or never subscribed, gets the FREE plan's.
     *
     * An entitled subscription with no plan row - a trial started before any
     * plan was seeded, which StartTrial allows on purpose - gets everything but
     * premium, which is what "entitled" meant before plans had features.
     *
     * @return list<Feature>
     */
    public static function featuresFor(User $account): array
    {
        $free = self::freeFeatures();
        $subscription = self::forAccount($account);

        if ($subscription === null || ! $subscription->isEntitled()) {
            return $free;
        }

        $paid = $subscription->plan?->featureList() ?? Feature::storable();

        return array_values(array_filter(
            Feature::cases(),
            fn (Feature $f): bool => in_array($f, $paid, true) || in_array($f, $free, true),
        ));
    }

    public static function allows(User $account, Feature $feature): bool
    {
        return in_array($feature, self::featuresFor($account), true);
    }

    /**
     * Refuses with FEATURE_LOCKED when the plan does not include it.
     *
     * @throws FeatureLockedException
     */
    public static function assert(User $account, Feature $feature): void
    {
        if (! self::allows($account, $feature)) {
            throw new FeatureLockedException($feature);
        }
    }

    /**
     * The FREE plan's features, or the built-in defaults if that row is gone.
     *
     * A missing row falls back to the defaults rather than to nothing: the
     * daily quiz vanishing for every unpaid family because a row was deleted
     * is the worse failure.
     *
     * @return list<Feature>
     */
    public static function freeFeatures(): array
    {
        return Plan::free()?->featureList() ?? Feature::freeDefaults();
    }
}
