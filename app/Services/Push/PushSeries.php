<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Enums\PushDestination;
use App\Models\PushBroadcast;
use App\Models\QuestionGroup;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;

/** What sending a scheduled announcement has in common, at its time or by hand. */
final class PushSeries
{
    /** Puts the next one of a repeating series in line: the first after `$after`. */
    public static function scheduleNext(PushBroadcast $broadcast, CarbonImmutable $after): void
    {
        if ($broadcast->repeat === null || $broadcast->repeat_from === null) {
            return;
        }

        $next = $broadcast->repeat->next($broadcast->repeat_from, $after);

        if ($broadcast->repeat_until !== null
            && PeriodKey::day($next) > $broadcast->repeat_until->toDateString()) {
            return;
        }

        $copy = $broadcast->replicate(['accounts', 'devices', 'delivered', 'failed', 'finished_at', 'note']);
        $copy->fill(['status' => PushBroadcast::SCHEDULED, 'scheduled_at' => $next])->save();
    }

    /** False when a tap would lead to a question group nobody can open. */
    public static function opens(PushBroadcast $broadcast): bool
    {
        return $broadcast->destination !== PushDestination::QuestionGroup
            || QuestionGroup::query()->live()->whereKey($broadcast->destination_id)->exists();
    }
}
