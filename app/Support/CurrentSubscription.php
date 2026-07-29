<?php

declare(strict_types=1);

namespace App\Support;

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
            ?? (int) config('quiz.subscription.included_students');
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
        return self::forAccount($account)?->allowsPremium() ?? false;
    }
}
