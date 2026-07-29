<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\ClaimDailyReward;
use App\Enums\RewardType;
use App\Http\Resources\RewardResource;
use App\Models\Reward;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RewardController extends BaseController
{
    /** The daily-login cycle, with today's position and whether it is still unclaimed. */
    public function index(Request $request, ClaimDailyReward $claim): JsonResponse
    {
        $user = $request->user();
        $profile = $user->profile()->firstOrCreate([]);
        $streakDay = max(1, $profile->streak_current);

        $cycle = Reward::query()
            ->where('type', RewardType::DailyLogin)
            ->active()
            ->orderBy('day_index')
            ->get();

        return $this->ok([
            'streak_day' => $streakDay,
            'today' => new RewardResource(Reward::forStreakDay($streakDay)),
            'available' => $claim->isAvailable($user),
            'cycle' => RewardResource::collection($cycle),
        ]);
    }

    public function claimDaily(Request $request, ClaimDailyReward $claim): JsonResponse
    {
        ['reward' => $reward, 'payload' => $payload, 'level_up' => $levelUp] = $claim($request->user());

        $profile = $request->user()->profile->fresh();

        return $this->ok([
            'reward' => new RewardResource($reward),
            'granted' => $payload,
            'level_up' => $levelUp,
            'xp_total' => $profile->xp_total,
            'coins' => $profile->coins,
        ], 'Reward claimed.');
    }
}
