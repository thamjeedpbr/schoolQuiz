<?php

declare(strict_types=1);

namespace App\Services\Scoring;

use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Support\PeriodKey;

/**
 * The single source of truth for points.
 *
 * A correct answer always earns something, however many attempts it took - but
 * later attempts earn less. The decay is what keeps the leaderboards honest:
 * because a retry is always worth less than getting it right first time, nobody
 * gains by answering wrong on purpose, and because it never reaches zero, a
 * student who perseveres is still rewarded.
 *
 * A wrong answer earns nothing, and there is no negative marking - that matches
 * the LSS/USS format.
 *
 * Everything here is configurable in config/quiz.php.
 */
final class PointsCalculator
{
    /**
     * Whether this answer may earn points at all. The only thing that stops it is
     * the daily cap, which exists so a marathon session cannot outweigh consistent
     * daily practice.
     */
    public function isScorable(Student $student): bool
    {
        return $this->scoredToday($student) < (int) config('quiz.scoring.daily_cap');
    }

    /**
     * Points for one answer.
     *
     * @param  int  $attempt  1 for the first try, 2 for the second, and so on
     * @param  int  $serverElapsedMs  the window the SERVER observed - never the
     *                                client's own figure, which cannot be trusted
     */
    public function points(
        Question $question,
        bool $isCorrect,
        bool $isScorable,
        int $attempt,
        int $serverElapsedMs,
    ): int {
        if (! $isCorrect || ! $isScorable) {
            return (int) config('quiz.scoring.wrong_points', 0);
        }

        $points = (int) round($question->pointsValue() * $this->decay($attempt));

        // A correct answer is worth something no matter how long it took to get there.
        $points = max($points, (int) config('quiz.scoring.min_points', 1));

        // The speed bonus is first-attempt only: it rewards knowing the answer,
        // not having seen the question before.
        if ($attempt === 1 && $this->earnsSpeedBonus($serverElapsedMs)) {
            $points += (int) config('quiz.scoring.speed_bonus.bonus');
        }

        return $points;
    }

    /**
     * The multiplier for a given attempt. The final configured value repeats, so a
     * fifth or tenth attempt is worth the same small amount as the fourth rather
     * than decaying away to nothing.
     */
    public function decay(int $attempt): float
    {
        /** @var list<float> $decay */
        $decay = config('quiz.scoring.attempt_decay', [1.0]);

        $index = min(max($attempt, 1), count($decay)) - 1;

        return (float) $decay[$index];
    }

    /**
     * XP is separate from points: points decide rankings, XP decides levels. XP is
     * awarded for answering at all, so practice always feels like progress even
     * once the daily scoring cap is reached.
     */
    public function xp(bool $isCorrect): int
    {
        return (int) config($isCorrect ? 'quiz.xp.correct' : 'quiz.xp.wrong');
    }

    public function scoredToday(Student $student): int
    {
        return QuestionResponse::query()
            ->where('student_id', $student->id)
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
