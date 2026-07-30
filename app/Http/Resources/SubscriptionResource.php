<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * What this account is entitled to, and what it has used.
 *
 * `slots_used` and `slots_total` are here so the app can show "2 of 2 children"
 * and grey out "Add a child" BEFORE the request fails - a limit you can see
 * coming is a feature, a limit you discover by being refused is a bug.
 */
final class SubscriptionResource extends BaseApiResource
{
    public function __construct(mixed $resource, private readonly int $slotsUsed = 0)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $subscription = $this->resource;

        return [
            'status' => $subscription->status->value,
            'status_label' => $subscription->status->label(),
            'is_entitled' => $subscription->isEntitled(),
            'is_trialing' => $subscription->isTrialing(),

            'plan' => $subscription->relationLoaded('plan') && $subscription->plan !== null
                ? [
                    'id' => $subscription->plan->id,
                    'code' => $subscription->plan->code,
                    'name' => $subscription->plan->translate('name'),
                ]
                : null,

            // What they are paying and how often, or null for a trial or a
            // goodwill grant that had no price behind it.
            'price' => $subscription->relationLoaded('price') && $subscription->price !== null
                ? [
                    'period' => $subscription->price->period->value,
                    'period_label' => $subscription->price->period->label(),
                    'amount' => $subscription->price->amount,
                    'amount_display' => PlanResource::rupees($subscription->price->amount),
                ]
                : null,

            'slots_total' => $subscription->studentSlots(),
            'slots_used' => $this->slotsUsed,
            'slots_free' => max(0, $subscription->studentSlots() - $this->slotsUsed),

            'starts_at' => $this->date('starts_at'),
            'ends_at' => $this->date('ends_at'),
            'trial_ends_at' => $this->date('trial_ends_at'),
            'days_remaining' => $subscription->daysRemaining(),
            'auto_renew' => $subscription->auto_renew,

            // Null when entitled: only the ordinary scoring cap applies.
            'daily_answer_limit' => $subscription->dailyAnswerLimit(),
        ];
    }
}
