<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\RecalculateLevelCurve;
use App\Models\Question;

/**
 * Keeps auto level targets in step with the question bank.
 *
 * Only a question that is, or was, pinned to a level can move a target, and only
 * when something that decides whether it counts has changed: the level itself,
 * publishing, verifying or its medium. Everything else - wording, options, the
 * explanation - leaves the curve alone.
 */
final class QuestionObserver
{
    private const COUNTED = ['level_id', 'status', 'verified_at', 'medium'];

    public function saved(Question $question): void
    {
        $pinned = $question->level_id !== null || $question->getOriginal('level_id') !== null;

        if (! $pinned) {
            return;
        }

        if ($question->wasRecentlyCreated || $question->wasChanged(self::COUNTED)) {
            app(RecalculateLevelCurve::class)->soon();
        }
    }

    public function deleted(Question $question): void
    {
        if ($question->level_id !== null) {
            app(RecalculateLevelCurve::class)->soon();
        }
    }
}
