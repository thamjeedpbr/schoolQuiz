<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\RankPeriod;
use Carbon\CarbonImmutable;

/**
 * The single source of truth for what "today", "this week", "this month" and
 * "this year" mean. Rollups, leaderboards, streaks and reward claims all key off
 * this, so no two features can disagree about where a period starts.
 */
final class PeriodKey
{
    public const ALL_TIME = 'ALL';

    public static function day(?CarbonImmutable $at = null): string
    {
        return self::at($at)->toDateString();            // 2026-07-28
    }

    public static function week(?CarbonImmutable $at = null): string
    {
        $at = self::at($at);

        return sprintf('%d-W%02d', $at->isoWeekYear, $at->isoWeek);   // 2026-W31
    }

    public static function month(?CarbonImmutable $at = null): string
    {
        return self::at($at)->format('Y-m');             // 2026-07
    }

    public static function year(?CarbonImmutable $at = null): string
    {
        return self::at($at)->format('Y');               // 2026
    }

    public static function for(RankPeriod $period, ?CarbonImmutable $at = null): string
    {
        return match ($period) {
            RankPeriod::Daily => self::day($at),
            RankPeriod::Weekly => self::week($at),
            RankPeriod::Monthly => self::month($at),
            RankPeriod::Yearly => self::year($at),
            RankPeriod::AllTime => self::ALL_TIME,
        };
    }

    /**
     * The inclusive date range a period key covers, for aggregating daily_student_stats.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(RankPeriod $period, ?CarbonImmutable $at = null): array
    {
        $at = self::at($at);

        return match ($period) {
            RankPeriod::Daily => [$at->startOfDay(), $at->endOfDay()],
            RankPeriod::Weekly => [$at->startOfWeek(), $at->endOfWeek()],
            RankPeriod::Monthly => [$at->startOfMonth(), $at->endOfMonth()],
            RankPeriod::Yearly => [$at->startOfYear(), $at->endOfYear()],
            RankPeriod::AllTime => [CarbonImmutable::create(2000, 1, 1), $at->endOfDay()],
        };
    }

    private static function at(?CarbonImmutable $at): CarbonImmutable
    {
        return $at ?? CarbonImmutable::now();
    }
}
