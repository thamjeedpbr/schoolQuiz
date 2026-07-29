<?php

declare(strict_types=1);

namespace App\Services\Scoring;

use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\User;
use App\Support\PeriodKey;

/**
 * The single source of truth for points.
 *
 * Points are the ranking currency, and they are awarded under three rules:
 *
 *  1. Wrong answers score zero. No negative marking - that matches LSS/USS.
 *  2. Only a question's FIRST attempt scores. A question answered wrong and later
 *     answered right earns nothing the second time. Without this, any student
 *     could farm the leaderboards by answering wrong on purpose and correcting,
 *     because wrong questions are re-served by design.
 *  3. A daily cap limits how many answers can score in one day.
 *
 * Everything above is configurable in config/quiz.php.
 */
final class PointsCalculator
{
    /**
     * Whether this answer is allowed to score at all.
     */
    public function isScorable(User $user, bool $isFirstAttempt): bool
    {
        if (config('quiz.scoring.first_attempt_only') && ! $isFirstAttempt) {
            return false;
        }

        return $this->scoredToday($user) < (int) config('quiz.scoring.daily_cap');
    }

    /**
     * Points for one answer. Zero unless it is both correct and scorable.
     *
     * The speed bonus is judged on `$serverElapsedMs` - the time the SERVER
     * observed between handing the question out and receiving the answer - never on
     * the client's own figure. A client that claims it answered in 10ms cannot buy
     * a bonus it did not earn.
     */
    public function points(Question $question, bool $isCorrect, bool $isScored, int $serverElapsedMs): int
    {
        if (! $isCorrect || ! $isScored) {
            return (int) config('quiz.scoring.wrong_points', 0);
        }

        $points = $question->pointsValue();

        if ($this->earnsSpeedBonus($serverElapsedMs)) {
            $points += (int) config('quiz.scoring.speed_bonus.bonus');
        }

        return $points;
    }

    /**
     * XP is separate from points: points decide rankings, XP decides levels. XP is
     * awarded for answering at all, so practice always feels like progress even
     * once the daily scoring cap is hit.
     */
    public function xp(bool $isCorrect): int
    {
        return (int) config($isCorrect ? 'quiz.xp.correct' : 'quiz.xp.wrong');
    }

    public function scoredToday(User $user): int
    {
        return QuestionResponse::query()
            ->where('user_id', $user->id)
            ->where('is_scored', true)
            ->whereDate('answered_at', PeriodKey::day())
            ->count();
    }

    private function earnsSpeedBonus(int $serverElapsedMs): bool
    {
        return config('quiz.scoring.speed_bonus.enabled')
            && $serverElapsedMs > 0
            && $serverElapsedMs <= (int) config('quiz.scoring.speed_bonus.within_ms');
    }
}
