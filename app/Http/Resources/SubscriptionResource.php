<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * What one student is entitled to, in their exam category.
 *
 * `slots_used` and `slots_total` are the ACCOUNT's children against its cap, so
 * the app can grey out "Add a child" BEFORE the request fails - a limit you can
 * see coming is a feature, a limit you discover by being refused is a bug.
 */
final class SubscriptionResource extends BaseApiResource
{
    public function __construct(mixed $resource, private readonly int $slotsUsed = 0, private readonly int $slotsTotal = 1)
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

            // Whose plan this is, and for which exam category - each child is
            // on their own.
            'student' => $subscription->relationLoaded('student') && $subscription->student !== null
                ? ['id' => $subscription->student->id, 'name' => $subscription->student->name]
                : null,
            'exam_category' => $subscription->relationLoaded('examCategory') && $subscription->examCategory !== null
                ? [
                    'id' => $subscription->examCategory->id,
                    'code' => $subscription->examCategory->code,
                    'name' => $subscription->examCategory->translate('name'),
                ]
                : null,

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

            'slots_total' => $this->slotsTotal,
            'slots_used' => $this->slotsUsed,
            'slots_free' => max(0, $this->slotsTotal - $this->slotsUsed),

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
