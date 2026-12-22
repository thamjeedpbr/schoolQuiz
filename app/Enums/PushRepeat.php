<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;
use Carbon\CarbonImmutable;

/** How often a scheduled announcement goes out again. */
enum PushRepeat: string
{
    use HasEnumHelpers;

    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Daily => 'Every day',
            self::Weekly => 'Every week',
            self::Monthly => 'Every month',
        };
    }

    /**
     * The first occurrence after `$after`, counted from the very first one: a
     * message set for the 31st goes out on the 28th of February and is back on
     * the 31st in March.
     */
    public function next(CarbonImmutable $from, CarbonImmutable $after): CarbonImmutable
    {
        $elapsed = max(0, (int) floor(match ($this) {
            self::Daily => $from->diffInDays($after),
            self::Weekly => $from->diffInWeeks($after),
            self::Monthly => $from->diffInMonths($after),
        }));

        // One either side: a clamped month end can be a step out.
        for ($n = max(0, $elapsed - 1); ; $n++) {
            $at = match ($this) {
                self::Daily => $from->addDays($n),
                self::Weekly => $from->addWeeks($n),
                self::Monthly => $from->addMonthsNoOverflow($n),
            };

            if ($at->greaterThan($after)) {
                return $at;
            }
        }
    }
}
