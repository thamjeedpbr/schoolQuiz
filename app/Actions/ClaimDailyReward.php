<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\RewardAlreadyClaimedException;
use App\Models\Reward;
use App\Models\RewardClaim;
use App\Models\User;
use App\Models\XpTransaction;
use App\Support\PeriodKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Grants today's daily-login reward.
 *
 * Which reward depends on how many days running the student has practised, so the
 * run is worth keeping. Claiming is idempotent: the unique index on
 * (user_id, reward_id, claimed_for_date) does the real work, and a second tap
 * collides rather than double-awarding - checking first would still leave a race
 * between two taps arriving together.
 */
final class ClaimDailyReward
{
    public function __construct(private readonly RecalculateLevel $recalculateLevel) {}

    /**
     * @return array{reward: Reward, payload: array<string, mixed>, level_up: bool}
     */
    public function __invoke(User $user): array
    {
        $profile = $user->profile()->firstOrCreate([]);
        $today = PeriodKey::day();

        $reward = Reward::forStreakDay(max(1, $profile->streak_current));

        if ($reward === null) {
            throw new RewardAlreadyClaimedException('There is no reward to claim right now.');
        }

        return DB::transaction(function () use ($user, $profile, $reward, $today): array {
            try {
                RewardClaim::query()->create([
                    'user_id' => $user->id,
                    'reward_id' => $reward->id,
                    'claimed_for_date' => $today,
                    'payload' => $reward->payload,
                ]);
            } catch (QueryException $e) {
                // 23000 - the unique index caught a repeat claim.
                if ($e->getCode() === '23000') {
                    throw new RewardAlreadyClaimedException;
                }

                throw $e;
            }

            $xp = (int) ($reward->payload['xp'] ?? 0);
            $coins = (int) ($reward->payload['coins'] ?? 0);

            if ($xp > 0) {
                XpTransaction::query()->create([
                    'user_id' => $user->id,
                    'amount' => $xp,
                    'reason' => 'daily_reward',
                    'source_type' => $reward->getMorphClass(),
                    'source_id' => $reward->id,
                ]);

                $profile->increment('xp_total', $xp);
            }

            if ($coins > 0) {
                $profile->increment('coins', $coins);
            }

            $profile->forceFill(['last_daily_reward_at' => now()])->save();
            $profile->refresh();

            return [
                'reward' => $reward,
                'payload' => $reward->payload,
                'level_up' => ($this->recalculateLevel)($profile),
            ];
        });
    }

    /** Whether today's reward is still unclaimed, for the rewards screen. */
    public function isAvailable(User $user): bool
    {
        $profile = $user->profile()->first();
        $reward = Reward::forStreakDay(max(1, $profile === null ? 1 : $profile->streak_current));

        if ($reward === null) {
            return false;
        }

        return ! RewardClaim::query()
            ->where('user_id', $user->id)
            ->where('reward_id', $reward->id)
            ->whereDate('claimed_for_date', PeriodKey::day())
            ->exists();
    }
}
