<?php

declare(strict_types=1);

namespace App\Services\Scoring;

/**
 * The single source of truth for XP - which decides a student's level and
 * nothing else. Points (PointsCalculator) decide the leaderboards.
 *
 * Every answer earns some, a wrong one included: a level measures practice. The
 * same attempt decay as points applies to both, so right first time always beats
 * wrong-then-right, and repeating one question soon pays next to nothing.
 *
 * A question that is new since the student joined pays extra when they get it
 * right first time. That touches XP only, never a leaderboard.
 */
final class XpCalculator
{
    public function __construct(private readonly PointsCalculator $points) {}

    /** @param  int  $attempt  1 for the first try, 2 for the second, and so on */
    public function xp(bool $isCorrect, int $attempt, bool $isNew = false): int
    {
        $base = (int) config($isCorrect ? 'quiz.xp.correct' : 'quiz.xp.wrong');

        if ($base <= 0) {
            return 0;
        }

        $xp = max(1, (int) round($base * $this->points->decay($attempt)));

        return $isCorrect && $attempt === 1 && $isNew
            ? $xp * max(1, (int) config('quiz.xp.new_question_multiplier'))
            : $xp;
    }
}
