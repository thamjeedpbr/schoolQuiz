<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\District;
use App\Models\Grade;
use App\Models\LeaderboardEntry;
use App\Models\School;
use App\Models\State;
use App\Models\SubDistrict;
use App\Services\Ranking\LeaderboardRefresher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the admin Leaderboards report shows around the table: a summary
 * of the board, its top three, its top twenty as bars, when it was rebuilt,
 * and the names of the areas a scoped board is split into.
 *
 * A scoped board (school, district...) is really one board per area, each
 * ranked from 1. With no area picked the report lists them all together, so
 * every row says which area it belongs to - otherwise "rank 1" repeats with
 * nothing to tell the rows apart.
 */
final class LeaderboardReport
{
    public function __construct(private readonly LeaderboardRefresher $refresher) {}

    /**
     * @param  Builder<LeaderboardEntry>  $board  the report's filters, unpaginated
     * @return array<string, mixed>
     */
    public function summary(Builder $board, RankScope $scope, RankPeriod $period, int $subjectId, int $examCategoryId, int $scopeId): array
    {
        $totals = (clone $board)->toBase()
            ->selectRaw('count(*) as students, max(points) as top, avg(points) as average, avg(accuracy) as accuracy')
            ->first();

        $group = LeaderboardRefreshGroup::forBoard($period, $subjectId, $examCategoryId);
        $areaIds = $scope === RankScope::Overall ? [] : (clone $board)->toBase()->distinct()->pluck('scope_id')->map(fn ($id): int => (int) $id)->all();

        // The podium and the chart only mean something on one board: overall,
        // or a scoped board with its area chosen.
        $single = $scope === RankScope::Overall || $scopeId !== 0;
        $top = $single
            ? (clone $board)->with(['student.grade', 'student.school'])->orderBy('rank')->orderBy('student_id')->limit(20)->get()
            : collect();

        return [
            'board' => [
                'students' => (int) ($totals->students ?? 0),
                'top' => (int) ($totals->top ?? 0),
                'average' => (int) round((float) ($totals->average ?? 0)),
                'accuracy' => round((float) ($totals->accuracy ?? 0), 1),
                'areas' => count($areaIds),
                'updated_at' => $this->refresher->updatedAt($group),
                'next_update_at' => $this->refresher->nextUpdateAt($group),
                'group' => $group->label(),
            ],
            'single' => $single,
            'podium' => $top->take(3),
            'topBars' => $top->map(fn (LeaderboardEntry $e): array => [
                'label' => '#'.$e->rank,
                'value' => $e->points,
                'title' => '#'.$e->rank.' '.($e->student->name ?? '').': '.number_format($e->points).' pts',
            ])->values()->all(),
            'areaNames' => $this->areaNames($scope, $areaIds),
            'certificateRank' => (int) config('quiz.ranking.certificate_max_rank'),
        ];
    }

    /**
     * id => name for the areas of a scoped board, sorted by name.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function areaNames(RankScope $scope, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $names = match ($scope) {
            RankScope::School => School::query()->whereKey($ids)->pluck('name_en', 'id'),
            RankScope::SubDistrict => SubDistrict::query()->whereKey($ids)->pluck('name_en', 'id'),
            RankScope::District => District::query()->whereKey($ids)->pluck('name_en', 'id'),
            RankScope::State => State::query()->whereKey($ids)->pluck('name_en', 'id'),
            RankScope::Grade => Grade::query()->whereKey($ids)->pluck('number', 'id')->map(fn ($n): string => "Class {$n}"),
            RankScope::Overall => collect(),
        };

        return $names->map(fn ($name): string => (string) $name)->sort()->all();
    }
}
