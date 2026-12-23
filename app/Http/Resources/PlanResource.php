<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Feature;
use App\Models\PlanPrice;
use App\Support\AppSettings;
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
        // Off under System -> Settings: no extra-child price is shown, because
        // checkout would refuse it.
        $extras = AppSettings::extraStudentsEnabled();

        return [
            'id' => $this->resource->id,
            'code' => $this->resource->code,
            'name' => $this->tr('name'),
            'description' => $this->tr('description'),
            // Which exam category this plan is sold to; null for every category.
            'exam_category' => $this->resource->relationLoaded('examCategory') && $this->resource->examCategory !== null
                ? [
                    'id' => $this->resource->examCategory->id,
                    'code' => $this->resource->examCategory->code,
                    'name' => $this->resource->examCategory->translate('name'),
                ]
                : null,
            'exam_category_id' => $this->resource->exam_category_id,
            // One plan covers one student; each child carries their own.
            'included_students' => 1,
            'includes_premium' => $this->resource->allows(Feature::PremiumQuestions),
            'trial_days' => $this->resource->trial_days,
            'is_trial' => $this->resource->isTrial(),
            // What nobody pays for. Listed so the pricing page can show what
            // the free tier includes beside what a plan adds.
            'is_free' => $this->resource->isFree(),
            'extra_students_available' => $extras,
            'features' => array_map(
                fn (Feature $feature): string => $feature->value,
                $this->resource->featureList(),
            ),

            'prices' => $this->resource->relationLoaded('prices')
                ? $this->resource->prices->map(fn (PlanPrice $price): array => [
                    'id' => $price->id,
                    'period' => $price->period->value,
                    'period_label' => $price->period->label(),
                    'months' => $price->period->months(),
                    'amount' => $price->amount,
                    'amount_display' => self::rupees($price->amount),

                    // The struck-through figure. Null when nothing is on offer -
                    // and the percent is computed here so no client invents one.
                    'base_amount' => $price->base_amount,
                    'base_amount_display' => $price->base_amount === null
                        ? null
                        : self::rupees($price->base_amount),
                    'has_discount' => $price->hasDiscount(),
                    'discount_percent' => $price->discountPercent(),
                    'savings_display' => $price->hasDiscount() ? self::rupees($price->savings()) : null,

                    // Null while extra children are switched off.
                    'extra_student_amount' => $extras ? $price->extra_student_amount : null,
                    'extra_student_display' => $extras ? self::rupees($price->extra_student_amount) : null,
                    'base_extra_student_amount' => $extras ? $price->base_extra_student_amount : null,
                    'base_extra_student_display' => ! $extras || $price->base_extra_student_amount === null
                        ? null
                        : self::rupees($price->base_extra_student_amount),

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
