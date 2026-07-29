<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\BadgeResource;
use App\Models\Badge;
use App\Http\Resources\SubjectResource;
use App\Models\Level;
use App\Models\QuestionResponse;
use App\Models\UserSubjectProgress;
use App\Support\PeriodKey;
use App\Enums\RankPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The profile screen: level, XP, points, streak and per-subject mastery.
 */
final class ProgressController extends BaseController
{
    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->profile()->firstOrCreate([]);

        $current = Level::forXp($profile->xp_total);
        $next = Level::nextAfter($profile->xp_total);

        $subjects = UserSubjectProgress::query()
            ->where('user_id', $user->id)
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
            ]);

        return $this->ok([
            'points_total' => $profile->points_total,
            'xp_total' => $profile->xp_total,
            'coins' => $profile->coins,

            'level' => [
                'number' => $profile->level,
                'title' => $current?->translate('title'),
                // Everything the app needs to draw the progress bar.
                'xp_into_level' => $current === null ? $profile->xp_total : $profile->xp_total - $current->xp_required,
                'xp_for_next' => $next?->xp_required,
                'xp_to_next' => $next === null ? null : max(0, $next->xp_required - $profile->xp_total),
                'is_max' => $next === null,
            ],

            'streak' => [
                'current' => $profile->streak_current,
                'best' => $profile->streak_best,
                'last_active_on' => $profile->last_activity_date?->toDateString(),
            ],

            'totals' => [
                'answered' => $profile->total_answered,
                'correct' => $profile->total_correct,
                'wrong' => $profile->total_wrong,
                'accuracy' => (float) $profile->accuracy,
                'time_spent_ms' => $profile->total_time_ms,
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
            ->where('user_id', $request->user()->id)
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
        $user = $request->user();

        // Explicitly loaded: strict mode forbids lazy loading, and this is a list
        // endpoint where an accidental query per badge would be exactly the bug
        // strict mode exists to catch.
        $held = $user->badges()->get()->keyBy('id');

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
