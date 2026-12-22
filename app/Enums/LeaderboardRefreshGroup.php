<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * The boards are rebuilt in three groups, each on its own interval an
 * administrator sets under System -> Settings -> Leaderboards.
 *
 * Split by cost: today's main and exam boards are a few cheap queries, today's
 * per-subject boards are roughly ten times that, and the longer periods sum up to
 * a whole year (or all time) of the daily rollup.
 *
 * Today's exam boards sit with the main boards, not the subject boards: the app
 * always shows a child their own exam's board, so it has to be exactly as fresh
 * as the all-exams board the panel shows - otherwise the two disagree for up to
 * one subject-board interval.
 */
enum LeaderboardRefreshGroup: string
{
    use HasEnumHelpers;

    /** Today, all subjects: the main board and one per exam category. */
    case Today = 'today';

    /** Today, one board per subject. */
    case TodayDetail = 'today_detail';

    /** This week, month, year and all time - main, subject and category boards. */
    case Longer = 'longer';

    public function label(): string
    {
        return match ($this) {
            self::Today => "Today's main and exam boards",
            self::TodayDetail => "Today's subject boards",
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

    /** Whether the group builds the per-subject boards. */
    public function buildsSubjects(): bool
    {
        return $this !== self::Today;
    }

    /** Whether the group builds the per-exam-category boards. */
    public function buildsCategories(): bool
    {
        return $this !== self::TodayDetail;
    }

    /** Which group keeps a given board up to date. */
    public static function forBoard(RankPeriod $period, int $subjectId = 0, int $examCategoryId = 0): self
    {
        if ($period !== RankPeriod::Daily) {
            return self::Longer;
        }

        // A subject board is built per subject only, never per subject AND exam,
        // so any subject id means the subject group.
        return $subjectId === 0 ? self::Today : self::TodayDetail;
    }
}
