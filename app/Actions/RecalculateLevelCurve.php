<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Medium;
use App\Models\Level;
use App\Models\Question;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Re-derives every level's effective `points_required` from the question bank.
 *
 * Walking up the levels in order:
 *
 *  - a **manual** level uses the points an administrator typed (`points_manual`);
 *  - an **auto** level sits `pinned(level below) x quiz.levels.auto_points_per_question`
 *    above the level below it. While that level has no questions it falls back
 *    to its manual value, so an empty level never makes the climb free.
 *
 * Whatever an auto level adds or removes is carried up to every level above it,
 * so a manual level keeps its distance from the one below rather than its
 * absolute number - otherwise a growing auto level would overtake the manual
 * level above it and the curve would stop being a curve. With no auto level at
 * all every level is exactly its manual value, as it was before.
 *
 * "Pinned" counts what a student can actually be served: published, verified,
 * `level_id` set. A child sees one medium, so it is the larger of Malayalam and
 * English, plus the any-medium questions both of them see.
 *
 * A student's level is derived from points and never goes down (RecalculateLevel),
 * so a target that rises only affects the next climb.
 */
final class RecalculateLevelCurve
{
    /**
     * Whether a recalculation is already waiting for a transaction to commit.
     *
     * An instance property on a scoped binding (AppServiceProvider), so it is
     * fresh for every request and queued job: a transaction that rolls back
     * drops its callback, and a static flag would then stay set for the life of
     * a queue worker.
     */
    private bool $pending = false;

    public function __invoke(): void
    {
        $counts = $this->questionCounts();
        $perQuestion = (int) config('quiz.levels.auto_points_per_question');

        // Each exam category climbs its own ladder, so each is a curve of its own.
        $ladders = Level::query()->orderBy('level_number')->get()->groupBy('exam_category_id');

        foreach ($ladders as $levels) {
            $this->climb($levels, $counts, $perQuestion);
        }
    }

    /**
     * One category's ladder, bottom to top.
     *
     * @param  Collection<int, Level>  $levels
     * @param  array<int, int>  $counts
     */
    private function climb(Collection $levels, array $counts, int $perQuestion): void
    {
        $offset = 0;
        $below = null;

        foreach ($levels as $level) {
            $count = $below === null ? 0 : ($counts[$below->id] ?? 0);

            $effective = $level->points_auto && $below !== null && $count > 0
                ? $below->points_required + $count * $perQuestion
                : $level->points_manual + $offset;

            $offset = $effective - $level->points_manual;

            if ($level->points_required !== $effective) {
                // A query, not save(): saving a level is what triggers this.
                Level::query()->whereKey($level->id)->update(['points_required' => $effective]);
                $level->points_required = $effective;
            }

            $below = $level;
        }
    }

    /**
     * Once per transaction, after it commits.
     *
     * A bulk edit or an import saves hundreds of questions inside one
     * transaction; the curve only needs working out once, from the final state.
     * Outside a transaction this runs straight away.
     */
    public function soon(): void
    {
        if ($this->pending) {
            return;
        }

        $this->pending = true;

        DB::afterCommit(function (): void {
            $this->pending = false;
            ($this)();
        });
    }

    /**
     * Servable questions pinned to each level, as one child would see them.
     *
     * @return array<int, int> level id => count
     */
    public function questionCounts(): array
    {
        $rows = Question::query()
            ->servable()
            ->whereNotNull('level_id')
            ->groupBy('level_id', 'medium')
            ->selectRaw('level_id, medium, count(*) as total')
            ->toBase()
            ->get();

        $byLevel = [];

        foreach ($rows as $row) {
            $medium = $row->medium === null ? 'any' : (string) $row->medium;
            $byLevel[(int) $row->level_id][$medium] = (int) $row->total;
        }

        $counts = [];

        foreach ($byLevel as $levelId => $mediums) {
            $perMedium = array_map(fn (Medium $m): int => $mediums[$m->value] ?? 0, Medium::cases());
            $counts[$levelId] = ($mediums['any'] ?? 0) + max($perMedium);
        }

        return $counts;
    }
}
