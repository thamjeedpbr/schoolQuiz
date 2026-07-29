<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ClaimDailyReward;
use App\Enums\RewardType;
use App\Http\Resources\RewardResource;
use App\Models\Reward;
use App\Support\CurrentStudent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Daily login rewards. Claiming is idempotent - one claim per reward per day, so a
 * retry on a flaky connection cannot pay twice.
 *
 * @group Progress and rewards
 */
final class RewardController extends BaseController
{
    /** The daily-login cycle, with today's position and whether it is still unclaimed. */
    public function index(Request $request, ClaimDailyReward $claim): JsonResponse
    {
        $student = CurrentStudent::from($request);
        $streakDay = max(1, $student->streak_current);

        $cycle = Reward::query()
            ->where('type', RewardType::DailyLogin)
            ->active()
            ->orderBy('day_index')
            ->get();

        return $this->ok([
            'streak_day' => $streakDay,
            'today' => new RewardResource(Reward::forStreakDay($streakDay)),
            'available' => $claim->isAvailable($student),
            'cycle' => RewardResource::collection($cycle),
        ]);
    }

    public function claimDaily(Request $request, ClaimDailyReward $claim): JsonResponse
    {
        $student = CurrentStudent::from($request);

        ['reward' => $reward, 'payload' => $payload, 'level_up' => $levelUp] = $claim($student);

        $student->refresh();

        return $this->ok([
            'reward' => new RewardResource($reward),
            'granted' => $payload,
            'level_up' => $levelUp,
            'xp_total' => $student->xp_total,
            'coins' => $student->coins,
        ], 'Reward claimed.');
    }
}
