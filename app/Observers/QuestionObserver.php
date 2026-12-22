<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\ContentStatus;
use App\Models\Question;

/**
 * Stamps the moment a question could first be served - published and verified,
 * in either order.
 *
 * Once, and never again: un-verifying a question to fix a typo and ticking it
 * back must not announce it to every child as new.
 */
final class QuestionObserver
{
    public function saving(Question $question): void
    {
        $attributes = $question->getAttributes();

        // A partial select that left the columns out cannot say either way.
        // (One created in this request never lists a column it left null.)
        if ($question->exists && ! $question->wasRecentlyCreated && ! array_key_exists('first_live_at', $attributes)) {
            return;
        }

        if (($attributes['first_live_at'] ?? null) === null
            && ($attributes['verified_at'] ?? null) !== null
            && ($attributes['status'] ?? null) === ContentStatus::Active->value) {
            $question->first_live_at = now()->toImmutable();
        }
    }
}
