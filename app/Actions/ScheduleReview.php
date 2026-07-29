<?php

declare(strict_types=1);

namespace App\Actions;

use Carbon\CarbonImmutable;

/**
 * Decides when a wrongly answered question comes back.
 *
 * The ladder widens with each wrong attempt (1h, 6h, 1d, 3d, 7d by default) and
 * the last interval repeats, so a question a student keeps missing keeps returning
 * without pestering them every hour forever.
 */
final class ScheduleReview
{
    public function __invoke(int $wrongAttempts): CarbonImmutable
    {
        /** @var list<string> $ladder */
        $ladder = config('quiz.review.ladder');

        $index = min(max($wrongAttempts, 1), count($ladder)) - 1;

        return CarbonImmutable::now()->add($ladder[$index]);
    }
}
