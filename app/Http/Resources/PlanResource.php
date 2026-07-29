<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PlanPrice;
use Illuminate\Http\Request;

/**
 * A plan and every cadence it is sold at.
 *
 * Money crosses the wire in BOTH forms: `amount` in paise for arithmetic, and
 * `amount_display` already formatted, so no client has to know that Indian
 * grouping is 1,69,900 rather than 169,900.
 */
final class PlanResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name' => $this->tr('name'),
            'description' => $this->tr('description'),
            'included_students' => $this->resource->included_students,
            'includes_premium' => $this->resource->includes_premium,
            'trial_days' => $this->resource->trial_days,
            'is_trial' => $this->resource->isTrial(),

            'prices' => $this->resource->relationLoaded('prices')
                ? $this->resource->prices->map(fn (PlanPrice $price): array => [
                    'id' => $price->id,
                    'period' => $price->period->value,
                    'period_label' => $price->period->label(),
                    'months' => $price->period->months(),
                    'amount' => $price->amount,
                    'amount_display' => self::rupees($price->amount),
                    'extra_student_amount' => $price->extra_student_amount,
                    'extra_student_display' => self::rupees($price->extra_student_amount),
                    'currency' => $price->currency,
                ])->values()
                : [],
        ];
    }

    /** Paise to a rupee string, grouped the Indian way. */
    public static function rupees(int $paise): string
    {
        $rupees = intdiv($paise, 100);
        $digits = (string) $rupees;

        if (strlen($digits) <= 3) {
            return '₹'.$digits;
        }

        // Last three digits, then pairs: 169900 -> 1,69,900
        $last = substr($digits, -3);
        $rest = substr($digits, 0, -3);
        $grouped = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;

        return '₹'.$grouped.','.$last;
    }
}
