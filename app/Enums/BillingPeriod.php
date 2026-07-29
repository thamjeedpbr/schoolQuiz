<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * How often a subscription is charged.
 *
 * A longer cycle is a separate PRICE, never a multiple of the monthly one -
 * discounting the longer commitment is the whole reason to offer it, and that
 * discount is a number somebody decides.
 */
enum BillingPeriod: string
{
    case Monthly = 'monthly';
    case HalfYearly = 'half_yearly';
    case Yearly = 'yearly';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly',
            self::HalfYearly => '6 months',
            self::Yearly => 'Yearly',
        };
    }

    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::HalfYearly => 6,
            self::Yearly => 12,
        };
    }

    /** When a cycle starting now would end. */
    public function endsAfter(CarbonImmutable $start): CarbonImmutable
    {
        return $start->addMonthsNoOverflow($this->months());
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
