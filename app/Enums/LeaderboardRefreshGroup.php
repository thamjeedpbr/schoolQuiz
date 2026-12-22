<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * The boards are rebuilt in three groups, each on its own interval an
 * administrator sets under System -> Settings -> Leaderboards.
 *
 * Split by cost: today's main boards are six cheap queries, today's per-subject
 * and per-category boards are roughly twelve times that, and the longer periods
 * sum up to a whole year (or all time) of the daily rollup.
 */
enum LeaderboardRefreshGroup: string
{
    use HasEnumHelpers;

    /** Today, all subjects and all exam categories. */
    case Today = 'today';

    /** Today, one board per subject and per exam category. */
    case TodayDetail = 'today_detail';

    /** This week, month, year and all time - main, subject and category boards. */
    case Longer = 'longer';

    public function label(): string
    {
        return match ($this) {
            self::Today => "Today's boards",
            self::TodayDetail => "Today's subject and exam boards",
            self::Longer => 'Week, month, year and all-time boards',
        };
    }

    /** The AppSettings key holding this group's interval in minutes (0 = nightly). */
    public function settingKey(): string
    {
        return 'leaderboard_refresh_'.$this->value;
    }

    /** @return list<RankPeriod> */
    public function periods(): array
    {
        return match ($this) {
            self::Today, self::TodayDetail => [RankPeriod::Daily],
            self::Longer => [RankPeriod::Weekly, RankPeriod::Monthly, RankPeriod::Yearly, RankPeriod::AllTime],
        };
    }

    /** Whether the group builds the all-subjects, all-categories board. */
    public function buildsMain(): bool
    {
        return $this !== self::TodayDetail;
    }

    /** Whether the group builds the per-subject and per-category boards. */
    public function buildsDetail(): bool
    {
        return $this !== self::Today;
    }

    /** Which group keeps a given board up to date. */
    public static function forBoard(RankPeriod $period, int $subjectId = 0, int $examCategoryId = 0): self
    {
        if ($period !== RankPeriod::Daily) {
            return self::Longer;
        }

        return $subjectId === 0 && $examCategoryId === 0 ? self::Today : self::TodayDetail;
    }
}
