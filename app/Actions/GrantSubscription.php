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
use Illuminate\Support\Facades\DB;

/**
 * An administrator giving an account access by hand.
 *
 * Support needs this on day one, before any gateway exists and long after: a
 * family who paid by bank transfer, a refund, a goodwill extension, a school
 * given a term for free. Doing it by editing the database directly is how a
 * subscription ends up in a state nothing else understands.
 *
 * Every grant writes a history row naming the administrator and their reason.
 * That is the point of doing it here rather than in a form handler.
 */
final class GrantSubscription
{
    /**
     * @param  array{plan_id?: int|null, extra_students?: int, ends_at?: string|CarbonImmutable, status?: string, reason?: string|null}  $data
     */
    public function __invoke(User $account, array $data, ?User $performedBy = null): Subscription
    {
        return DB::transaction(function () use ($account, $data, $performedBy): Subscription {
            $subscription = $account->subscription()->first()
                ?? new Subscription(['user_id' => $account->id]);

            $before = $this->snapshot($subscription);

            $plan = isset($data['plan_id']) ? Plan::query()->find($data['plan_id']) : $subscription->plan;

            $endsAt = isset($data['ends_at'])
                ? CarbonImmutable::parse($data['ends_at'])->endOfDay()
                : ($subscription->ends_at ?? CarbonImmutable::now());

            $subscription->fill([
                'user_id' => $account->id,
                'plan_id' => $plan?->id,
                'status' => $data['status'] ?? SubscriptionStatus::Active->value,
                // Taken from the plan on a change, because slots are what the
                // plan means - but the value is stored, never read through.
                'included_students' => $plan !== null
                    ? $plan->included_students
                    : ($subscription->included_students ?: (int) config('quiz.subscription.included_students')),
                'extra_students' => (int) ($data['extra_students'] ?? $subscription->extra_students ?? 0),
                'starts_at' => $subscription->starts_at ?? CarbonImmutable::now(),
                'ends_at' => $endsAt,
                'trial_ends_at' => $subscription->trial_ends_at,
            ]);

            $subscription->save();

            $this->record($subscription, $before, $data['reason'] ?? null, $performedBy);

            return $subscription->refresh();
        });
    }

    /**
     * Files the change, choosing the narrowest type that describes it - a
     * history that says "granted" for everything is a log, not a history.
     *
     * @param  array<string, mixed>  $before
     */
    private function record(
        Subscription $subscription,
        array $before,
        ?string $reason,
        ?User $performedBy,
    ): void {
        $after = $this->snapshot($subscription);
        $changed = array_keys(array_diff_assoc($after, $before));

        $type = match (true) {
            $before === [] => SubscriptionEventType::Granted,
            $changed === ['extra_students'] => SubscriptionEventType::SlotsChanged,
            $changed === ['ends_at'] => SubscriptionEventType::Extended,
            $changed === ['plan_id'] => SubscriptionEventType::PlanChanged,
            default => SubscriptionEventType::Granted,
        };

        SubscriptionEvent::query()->create([
            'subscription_id' => $subscription->id,
            'user_id' => $subscription->user_id,
            'type' => $type,
            'summary' => $this->summarise($subscription, $type),
            'performed_by' => $performedBy?->id,
            'performed_by_name' => $performedBy?->name,
            'reason' => $reason,
            'changes' => ['before' => $before, 'after' => $after],
        ]);
    }

    private function summarise(Subscription $subscription, SubscriptionEventType $type): string
    {
        $plan = $subscription->plan?->translate('name') ?? 'no plan';
        $slots = $subscription->studentSlots();

        return match ($type) {
            SubscriptionEventType::SlotsChanged => "Student slots set to {$slots}.",
            SubscriptionEventType::Extended => 'Extended to '.$subscription->ends_at->toFormattedDateString().'.',
            SubscriptionEventType::PlanChanged => "Moved to {$plan}.",
            default => "Set to {$plan}, {$slots} students, until "
                .$subscription->ends_at->toFormattedDateString().'.',
        };
    }

    /** @return array<string, mixed> */
    private function snapshot(Subscription $subscription): array
    {
        if (! $subscription->exists) {
            return [];
        }

        return [
            'plan_id' => $subscription->plan_id,
            'status' => $subscription->status->value,
            'included_students' => $subscription->included_students,
            'extra_students' => $subscription->extra_students,
            'ends_at' => $subscription->ends_at->toDateString(),
        ];
    }
}
