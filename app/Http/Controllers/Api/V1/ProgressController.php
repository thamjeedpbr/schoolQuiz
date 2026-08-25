<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\RankPeriod;
use App\Http\Resources\BadgeResource;
use App\Http\Resources\SubjectResource;
use App\Models\Badge;
use App\Models\Level;
use App\Models\QuestionResponse;
use App\Models\UserSubjectProgress;
use App\Support\CurrentStudent;
use App\Support\PeriodKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The profile screen: level, XP, points, streak and per-subject mastery.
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

        $current = Level::forXp($student->xp_total);
        $next = Level::nextAfter($student->xp_total);

        /*
         * The per-subject rows are the expensive half of this endpoint - a query,
         * a subject eager-load and a resource per row - and the home screen uses
         * none of it: four numbers from `level` and `totals`, and nothing else.
         *
         * Opt-OUT rather than opt-in, deliberately. The Flutter app and the
         * progress screen both want the breakdown, and a default that silently
         * stopped sending it would break them quietly.
         */
        $subjects = $request->boolean('subjects', true)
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
                    'streak_correct' => $p->streak_correct,
                ])
            : [];

        return $this->ok([
            'points_total' => $student->points_total,
            'xp_total' => $student->xp_total,
            'coins' => $student->coins,

            'level' => [
                'number' => $student->level,
                'title' => $current?->translate('title'),
                // Everything the app needs to draw the progress bar.
                'xp_into_level' => $current === null ? $student->xp_total : $student->xp_total - $current->xp_required,
                'xp_for_next' => $next?->xp_required,
                'xp_to_next' => $next === null ? null : max(0, $next->xp_required - $student->xp_total),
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

        $responses = QuestionResponse::query()
            ->where('student_id', CurrentStudent::from($request)->id)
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
            'xp' => (int) (clone $responses)->sum('xp_awarded'),
            'time_spent_ms' => (int) (clone $responses)->sum('time_taken_ms'),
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

        $badges = Badge::query()
            ->active()
            ->ordered()
            ->get()
            ->each(function (Badge $badge) use ($held): void {
                $badge->setRelation('pivot', $held->get($badge->id)?->pivot);
            });

        return $this->ok(BadgeResource::collection($badges));
    }
}
