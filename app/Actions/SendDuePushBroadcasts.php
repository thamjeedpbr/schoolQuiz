<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\DeliverPushBroadcast;
use App\Models\PushBroadcast;
use App\Services\Push\PushSeries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sends the scheduled announcements whose time has come, and puts the next one
 * of a repeating series in line.
 *
 * Each row is claimed by moving it out of `scheduled` under a lock, so a second
 * scheduler, or an administrator cancelling or pressing "Send now" at that very
 * moment, cannot make it go out twice or go out after "cancelled".
 */
final class SendDuePushBroadcasts
{
    /** @return int how many were handed to the queue */
    public function __invoke(): int
    {
        $sent = 0;

        $due = PushBroadcast::query()
            ->where('status', PushBroadcast::SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->pluck('id');

        foreach ($due as $id) {
            $sent += DB::transaction(fn (): bool => $this->send((int) $id), attempts: 3) ? 1 : 0;
        }

        return $sent;
    }

    private function send(int $id): bool
    {
        $now = CarbonImmutable::now();
        $broadcast = PushBroadcast::query()->lockForUpdate()->find($id);

        // Cancelled or moved to another time since the list was read.
        if ($broadcast === null || $broadcast->status !== PushBroadcast::SCHEDULED
            || $broadcast->scheduled_at === null || $broadcast->scheduled_at->greaterThan($now)) {
            return false;
        }

        PushSeries::scheduleNext($broadcast, $now);

        $problem = $this->problem($broadcast, $now);

        if ($problem !== null) {
            $broadcast->update(['status' => PushBroadcast::SKIPPED, 'note' => $problem, 'finished_at' => $now]);

            return false;
        }

        $broadcast->update(['status' => PushBroadcast::QUEUED]);
        DeliverPushBroadcast::dispatch($broadcast->id)->afterCommit();

        return true;
    }

    /** Why it should not go out any more, or null. */
    private function problem(PushBroadcast $broadcast, CarbonImmutable $now): ?string
    {
        // "Starts in ten minutes" is worse than nothing three hours later.
        if ($broadcast->scheduled_at?->addMinutes((int) config('quiz.push.late_minutes'))->lessThan($now)) {
            return 'Not sent: the scheduler was not running at its time.';
        }

        if (! PushSeries::opens($broadcast)) {
            return 'Not sent: its question group was not live.';
        }

        return null;
    }
}
