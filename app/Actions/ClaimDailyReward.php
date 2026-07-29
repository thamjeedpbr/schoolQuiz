<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\RewardAlreadyClaimedException;
use App\Models\Reward;
use App\Models\RewardClaim;
use App\Models\Student;
use App\Models\XpTransaction;
use App\Support\PeriodKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Grants today's daily-login reward to one student.
 *
 * Which reward depends on how many days running that student has practised, so the
 * run is worth keeping. Claiming is idempotent: the unique index on
 * (student_id, reward_id, claimed_for_date) does the real work, and a second tap
 * collides rather than double-awarding - checking first would still leave a race
 * between two taps arriving together.
 *
 * Rewards belong to the student, not the account: two children sharing one login
 * each keep their own streak and claim separately.
 */
final class ClaimDailyReward
{
    public function __construct(private readonly RecalculateLevel $recalculateLevel) {}

    /**
     * @return array{reward: Reward, payload: array<string, mixed>, level_up: bool}
     */
    public function __invoke(Student $student): array
    {
        $today = PeriodKey::day();
        $reward = Reward::forStreakDay(max(1, $student->streak_current));

        if ($reward === null) {
            throw new RewardAlreadyClaimedException('There is no reward to claim right now.');
        }

        return DB::transaction(function () use ($student, $reward, $today): array {
            try {
                RewardClaim::query()->create([
                    'student_id' => $student->id,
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
                    'student_id' => $student->id,
                    'amount' => $xp,
                    'reason' => 'daily_reward',
                    'source_type' => $reward->getMorphClass(),
                    'source_id' => $reward->id,
                ]);

                $student->increment('xp_total', $xp);
            }

            if ($coins > 0) {
                $student->increment('coins', $coins);
            }

            $student->forceFill(['last_daily_reward_at' => now()])->save();
            $student->refresh();

            return [
                'reward' => $reward,
                'payload' => $reward->payload,
                'level_up' => ($this->recalculateLevel)($student),
            ];
        });
    }

    /** Whether today's reward is still unclaimed, for the rewards screen. */
    public function isAvailable(Student $student): bool
    {
        $reward = Reward::forStreakDay(max(1, $student->streak_current));

        if ($reward === null) {
            return false;
        }

        return ! RewardClaim::query()
            ->where('student_id', $student->id)
            ->where('reward_id', $reward->id)
            ->whereDate('claimed_for_date', PeriodKey::day())
            ->exists();
    }
}
