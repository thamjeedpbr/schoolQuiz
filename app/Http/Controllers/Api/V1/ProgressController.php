<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AnswerSource;
use App\Enums\RankPeriod;
use App\Http\Resources\BadgeResource;
use App\Http\Resources\SubjectResource;
use App\Models\Badge;
use App\Models\Level;
use App\Models\QuestionResponse;
use App\Models\UserSubjectProgress;
use App\Support\CurrentStudent;
use App\Support\PeriodKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The profile screen: level, points and how each subject is going.
 *
 * @group Progress and rewards
 */
final class ProgressController extends BaseController
{
    public function progress(Request $request): JsonResponse
    {
        $request->validate([
            // `?subjects=0` drops the per-subject breakdown.
            'subjects' => ['nullable', 'boolean'],
        ]);

        $student = CurrentStudent::from($request);

        $current = Level::forPoints($student->points_total);
        $next = Level::nextAfter($student->points_total);

        /*
         * The per-subject rows are the expensive half of this endpoint - a query,
         * a subject eager-load and a resource per row - and the home screen uses
         * none of it: four numbers from `level` and `totals`, and nothing else.
         *
         * Opt-OUT rather than opt-in, deliberately. The Flutter app and the
         * progress screen both want the breakdown, and a default that silently
         * stopped sending it would break them quietly.
         */
        $withSubjects = $request->boolean('subjects', true);

        // What each subject has scored. Summed from the answers themselves, the
        // same rows the leaderboards are built from.
        $points = $withSubjects
            ? QuestionResponse::query()
                ->where('student_id', $student->id)
                ->groupBy('subject_id')
                ->selectRaw('subject_id, SUM(points_awarded) as points')
                ->pluck('points', 'subject_id')
            : collect();

        $subjects = $withSubjects
            ? UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->with('subject')
                ->get()
                ->map(fn (UserSubjectProgress $p): array => [
                    'subject' => new SubjectResource($p->subject),
                    'current_difficulty' => $p->current_difficulty->value,
                    'answered' => $p->answered,
                    'correct' => $p->correct,
                    'wrong' => $p->wrong,
                    'accuracy' => (float) $p->accuracy,
                    'mastery' => (float) $p->mastery,
                    'points' => (int) ($points[$p->subject_id] ?? 0),
                    'streak_correct' => $p->streak_correct,
                ])
            : [];

        return $this->ok([
            'points_total' => $student->points_total,
            'coins' => $student->coins,

            'level' => [
                'number' => $student->level,
                'title' => $current?->translate('title'),
                // Everything the app needs to draw the progress bar.
                'points_into_level' => $current === null ? $student->points_total : $student->points_total - $current->points_required,
                'points_for_next' => $next?->points_required,
                'points_to_next' => $next === null ? null : max(0, $next->points_required - $student->points_total),
                'is_max' => $next === null,
            ],

            'streak' => [
                'current' => $student->streak_current,
                'best' => $student->streak_best,
                'last_active_on' => $student->last_activity_date?->toDateString(),
            ],

            'totals' => [
                'answered' => $student->total_answered,
                'correct' => $student->total_correct,
                'wrong' => $student->total_wrong,
                'accuracy' => (float) $student->accuracy,
                'time_spent_ms' => $student->total_time_ms,
            ],

            'subjects' => $subjects,
        ]);
    }

    /**
     * Activity over a period. Reads question_responses directly - once M5 lands its
     * rollup table, this switches to that without changing the response shape.
     */
    public function stats(Request $request): JsonResponse
    {
        $request->validate([
            'period' => ['nullable', Rule::enum(RankPeriod::class)],
        ]);

        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::Weekly;
        [$from, $to] = PeriodKey::range($period);

        // Activity in the app only: what a child answered on WhatsApp still
        // scores and ranks everywhere else, but is left out of these counts.
        $responses = QuestionResponse::query()
            ->where('student_id', CurrentStudent::from($request)->id)
            ->where('source', AnswerSource::App)
            ->whereBetween('answered_at', [$from, $to]);

        $answered = (clone $responses)->count();
        $correct = (clone $responses)->where('is_correct', true)->count();

        return $this->ok([
            'period' => $period->value,
            'period_key' => PeriodKey::for($period),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'answered' => $answered,
            'correct' => $correct,
            'wrong' => $answered - $correct,
            'accuracy' => $answered > 0 ? round($correct / $answered * 100, 2) : 0.0,
            'points' => (int) (clone $responses)->sum('points_awarded'),
            'time_spent_ms' => (int) (clone $responses)->sum('time_taken_ms'),
        ]);
    }

    /**
     * The whole level ladder, with this student's position on it.
     *
     * `me/progress` answers "where am I"; this answers "where am I going". The
     * app draws a journey map from it - every level a child has passed, the one
     * they are on, and the ones still locked - which needs the rungs above them,
     * and those are the one thing `me/progress` cannot say.
     *
     * The curve is rows, not code (see the Level model), so this reads it rather
     * than assuming ten levels: re-costing or adding one changes the map without
     * a deploy on either side.
     */
    public function journey(Request $request): JsonResponse
    {
        $student = CurrentStudent::from($request);

        $levels = Level::query()->orderBy('level_number')->get();
        $current = Level::forPoints($student->points_total);
        $next = Level::nextAfter($student->points_total);

        return $this->ok([
            'points_total' => $student->points_total,

            // The same shape as me/progress `level`, so the app has one type for
            // "where this child stands" rather than two that must agree.
            'level' => [
                'number' => $student->level,
                'title' => $current?->translate('title'),
                'points_into_level' => $current === null ? $student->points_total : $student->points_total - $current->points_required,
                'points_for_next' => $next?->points_required,
                'points_to_next' => $next === null ? null : max(0, $next->points_required - $student->points_total),
                'is_max' => $next === null,
            ],

            'levels' => $levels->map(fn (Level $level): array => [
                'number' => $level->level_number,
                'title' => $level->translate('title'),
                'points_required' => $level->points_required,

                /*
                 * Three states, decided here rather than by the app comparing
                 * numbers - "done" is a level strictly below the one they are on,
                 * and a child sitting exactly on level 5's threshold is ON level
                 * 5, not through it. That off-by-one is worth owning once.
                 */
                'state' => match (true) {
                    $level->level_number < $student->level => 'done',
                    $level->level_number === $student->level => 'current',
                    default => 'locked',
                },

                // 0 on everything reached. What is still to earn, not the total.
                'points_to_unlock' => max(0, $level->points_required - $student->points_total),

                // What reaching it pays, when an admin has set one. Null is the
                // common case and means "the level itself is the reward".
                'reward' => $level->reward,
            ])->all(),
        ]);
    }

    /**
     * Every badge, earned or not, with progress towards the ones still to come -
     * so the app can show the whole set rather than only what has been achieved.
     */
    public function badges(Request $request): JsonResponse
    {
        $student = CurrentStudent::from($request);

        // Explicitly loaded: strict mode forbids lazy loading, and this is a list
        // endpoint where an accidental query per badge would be exactly the bug
        // strict mode exists to catch.
        $held = $student->badges()->get()->keyBy('id');

        $earnedIds = $held->filter(fn (Badge $badge): bool => $badge->pivot?->getAttribute('earned_at') !== null)->keys()->all();
        $topLevel = (int) Level::query()->max('level_number');

        // A badge switched off in the panel stops being offered, but a child who
        // already earned it keeps it.
        $badges = Badge::query()
            ->where(fn (Builder $q) => $q->where('is_active', true)->orWhereIn('id', $earnedIds))
            ->ordered()
            ->get()
            ->each(function (Badge $badge) use ($held, $student, $topLevel): void {
                $badge->setRelation('pivot', $held->get($badge->id)?->pivot);
                $badge->setAttribute('locked', ! $badge->isOpenTo($student, $topLevel));
            });

        return $this->ok(BadgeResource::collection($badges));
    }
}
