<?php

declare(strict_types=1);

namespace App\Services\Ranking;

use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
use App\Models\LeaderboardRefresh;
use App\Models\Subject;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;

/**
 * Keeps each group of leaderboards as fresh as the administrator asked.
 *
 * The scheduler calls `quiz:refresh-leaderboards <group>` every minute; this
 * decides whether the group is due (its interval has passed, it is the nightly
 * slot, or somebody pressed "Refresh now") and rebuilds it if so. A minute is
 * therefore the freshest a board can be - "live" in the panel means that.
 *
 * The interval is minutes, read from AppSettings; 0 means nightly at
 * NIGHTLY_AT, when nobody is competing for the database.
 */
final class LeaderboardRefresher
{
    public const NIGHTLY_AT = '01:15';

    /** What the panel offers, in minutes. 0 is "nightly". */
    public const INTERVALS = [1, 5, 10, 15, 30, 60, 180, 360, 720, 0];

    public function __construct(private readonly LeaderboardBuilder $builder) {}

    /** Minutes between rebuilds; 0 = nightly. */
    public function interval(LeaderboardRefreshGroup $group): int
    {
        $minutes = (int) AppSettings::get($group->settingKey());

        return in_array($minutes, self::INTERVALS, true) ? $minutes : 0;
    }

    public function record(LeaderboardRefreshGroup $group): ?LeaderboardRefresh
    {
        return LeaderboardRefresh::query()->find($group->value);
    }

    /** When the group's boards were last rebuilt - what "updated 5 min ago" counts from. */
    public function updatedAt(LeaderboardRefreshGroup $group): ?CarbonImmutable
    {
        $at = $this->record($group)?->built_at;

        return $at === null ? null : CarbonImmutable::instance($at);
    }

    /** When the next rebuild is expected, or null if it is due right now. */
    public function nextUpdateAt(LeaderboardRefreshGroup $group, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $record = $this->record($group);

        if ($this->isDue($group, $now, $record)) {
            return null;
        }

        $interval = $this->interval($group);

        if ($interval === 0) {
            $slot = $this->nightlySlot($now);

            return $slot->greaterThan($now) ? $slot : $slot->addDay();
        }

        /** @var LeaderboardRefresh $record isDue() is true without one */
        return CarbonImmutable::instance($record->built_at)->startOfMinute()->addMinutes($interval);
    }

    public function isDue(LeaderboardRefreshGroup $group, ?CarbonImmutable $now = null, ?LeaderboardRefresh $record = null): bool
    {
        $now ??= CarbonImmutable::now();
        $record ??= $this->record($group);

        if ($record?->built_at === null) {
            return true;
        }

        $built = CarbonImmutable::instance($record->built_at);

        if ($record->requested_at !== null && $record->requested_at->greaterThanOrEqualTo($built)) {
            return true;
        }

        $interval = $this->interval($group);

        if ($interval === 0) {
            $slot = $this->nightlySlot($now);

            return $now->greaterThanOrEqualTo($slot) && $built->lessThan($slot);
        }

        // Whole minutes, because the scheduler fires on the minute and a rebuild
        // that started at 10:00:04 must still count as due at 10:10:00.
        return $now->startOfMinute()->greaterThanOrEqualTo($built->startOfMinute()->addMinutes($interval));
    }

    /** "Refresh now" from the panel: picked up by the next scheduler minute. */
    public function request(LeaderboardRefreshGroup $group): void
    {
        LeaderboardRefresh::query()->updateOrCreate(
            ['group' => $group->value],
            ['requested_at' => now()],
        );
    }

    /**
     * Rebuild every board in the group and record when.
     *
     * @return array{boards: int, rows: int}
     */
    public function refresh(LeaderboardRefreshGroup $group): array
    {
        $startedAt = now();
        $started = hrtime(true);
        $boards = 0;
        $rows = 0;

        $subjects = $group->buildsSubjects() ? $this->activeSubjects() : [];
        $categoryIds = $group->buildsCategories() ? $this->activeCategoryIds() : [];

        foreach ($group->periods() as $period) {
            [$b, $r] = $this->buildPeriod($period, $group->buildsMain(), $subjects, $categoryIds);
            $boards += $b;
            $rows += $r;
        }

        LeaderboardRefresh::query()->updateOrCreate(
            ['group' => $group->value],
            [
                'built_at' => $startedAt,
                'boards' => $boards,
                'rows' => $rows,
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ],
        );

        return ['boards' => $boards, 'rows' => $rows];
    }

    /**
     * Every scope for one period: the main board and/or one per subject and
     * exam category.
     *
     * @param  array<int, int>  $subjects  subject id => the category its board is kept under
     * @param  list<int>  $categoryIds
     * @param  CarbonImmutable|null  $at  a moment inside the period to build; now by default
     * @return array{0: int, 1: int} boards, rows
     */
    public function buildPeriod(RankPeriod $period, bool $main, array $subjects, array $categoryIds, ?CarbonImmutable $at = null): array
    {
        $boards = 0;
        $rows = 0;

        foreach (RankScope::cases() as $scope) {
            // The board of everybody (category 0) is read by nothing once a
            // category exists - students and the admin reports both read a
            // category's own boards - so it is built only while none does.
            if ($main && $categoryIds === []) {
                $rows += $this->builder->build($scope, $period, $at);
                $boards++;
            }

            foreach ($subjects as $subjectId => $categoryId) {
                $rows += $this->builder->build($scope, $period, $at, subjectId: $subjectId, examCategoryId: $categoryId);
                $boards++;
            }

            foreach ($categoryIds as $categoryId) {
                $rows += $this->builder->build($scope, $period, $at, examCategoryId: $categoryId);
                $boards++;
            }
        }

        return [$boards, $rows];
    }

    /**
     * Only subjects anyone has actually answered - building empty boards for the
     * rest is pure waste - each with the category its board belongs to: a
     * subject is one category's, so its board is that category's too.
     *
     * @return array<int, int> subject id => board category id
     */
    public function activeSubjects(): array
    {
        $ids = DailyUserStat::query()
            ->where('subject_id', '!=', 0)
            ->distinct()
            ->pluck('subject_id');

        return Subject::query()
            ->whereIn('id', $ids)
            ->pluck('exam_category_id', 'id')
            ->map(fn (?int $categoryId): int => ExamCategory::boardId($categoryId))
            ->all();
    }

    /** @return list<int> */
    public function activeCategoryIds(): array
    {
        return ExamCategory::query()->active()->pluck('id')->map(fn (int $id): int => $id)->values()->all();
    }

    private function nightlySlot(CarbonImmutable $now): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', self::NIGHTLY_AT));

        return $now->setTime($hour, $minute);
    }
}
