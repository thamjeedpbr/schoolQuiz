<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What plays when a child taps a banner.
 *
 * A name, never a style or a file: each app draws the animation itself, and one
 * it does not know (an older version) simply plays nothing. So a case may be
 * added here before the apps know it, but a released one must never be renamed.
 */
enum BannerAnimation: string
{
    case RepublicDay = 'republic_day';

    public function label(): string
    {
        return match ($this) {
            self::RepublicDay => 'Republic Day (tricolour petals and a greeting)',
        };
    }
}
