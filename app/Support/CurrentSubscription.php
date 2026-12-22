<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Feature;
use App\Exceptions\FeatureLockedException;
use App\Models\Plan;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Resolves what a student may do, from their subscription.
 *
 * Mirrors CurrentStudent deliberately: one place that answers "what may this
 * caller do", rather than every endpoint loading a relation and guessing.
 *
 * Subscriptions belong to the STUDENT, one per exam category, so two children on
 * one account can be on different plans (an LSS plan and a USS plan, at different
 * prices). Which one applies is the row for the category the student is in now -
 * see Student::currentSubscription().
 *
 * A student with no row for their category - or no student at all, an
 * account-level token - is treated as LAPSED, not as unlimited. Absent
 * entitlement is never full entitlement.
 */
final class CurrentSubscription
{
    /** The subscription of the student the request acts as. */
    public static function tryFrom(Request $request): ?Subscription
    {
        $student = CurrentStudent::tryFrom($request);

        return $student === null ? null : self::forStudent($student);
    }

    public static function forStudent(Student $student): ?Subscription
    {
        return $student->currentSubscription();
    }

    /**
     * How many children this account may hold. Every child carries its own
     * plan, so this is a plain cap, not something a plan sells.
     */
    public static function slotsFor(User $account): int
    {
        $max = config('quiz.subscription.max_students');

        // Null: no cap of its own. Kept finite so a runaway client cannot
        // create children without end.
        return $max === null ? 20 : (int) $max;
    }

    /**
     * The daily answer allowance: null for unlimited, an integer for a lapsed
     * student. No subscription means lapsed.
     */
    public static function dailyLimitFor(Student $student): ?int
    {
        $subscription = self::forStudent($student);

        return $subscription === null
            ? (int) config('quiz.subscription.lapsed_daily_limit')
            : $subscription->dailyAnswerLimit();
    }

    public static function allowsPremium(?Student $student): bool
    {
        return self::allows($student, Feature::PremiumQuestions);
    }

    /**
     * Every feature this student may use right now.
     *
     * An entitled student gets their plan's features - and the free ones too,
     * so a paid plan can never offer less than paying nothing. Anyone else,
     * lapsed, never subscribed or no student at all, gets the FREE plan's.
     *
     * An entitled subscription with no plan row - a trial started before any
     * plan was seeded, which StartTrial allows on purpose - gets everything but
     * premium, which is what "entitled" meant before plans had features.
     *
     * @return list<Feature>
     */
    public static function featuresFor(?Student $student): array
    {
        $free = self::freeFeatures();
        $subscription = $student === null ? null : self::forStudent($student);

        if ($subscription === null || ! $subscription->isEntitled()) {
            return $free;
        }

        $paid = $subscription->plan?->featureList() ?? Feature::storable();

        return array_values(array_filter(
            Feature::cases(),
            fn (Feature $f): bool => in_array($f, $paid, true) || in_array($f, $free, true),
        ));
    }

    public static function allows(?Student $student, Feature $feature): bool
    {
        return in_array($feature, self::featuresFor($student), true);
    }

    /**
     * Refuses with FEATURE_LOCKED when the plan does not include it.
     *
     * @throws FeatureLockedException
     */
    public static function assert(?Student $student, Feature $feature): void
    {
        if (! self::allows($student, $feature)) {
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
