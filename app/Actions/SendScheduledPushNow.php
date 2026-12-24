<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\DeliverPushBroadcast;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Services\Push\PushSendLimit;
use App\Services\Push\PushSeries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Send now" on an announcement that is waiting for its time.
 *
 * A one-time one goes out and is no longer waiting. A repeating one goes out
 * once more, as a copy, and keeps its schedule - unless its own time is only
 * minutes away (or has just come), when this IS that time's send and the next
 * one is put in line, so families do not get it twice in a row.
 *
 * Everything is decided holding the row's lock, the one SendDuePushBroadcasts
 * takes: whichever comes second finds it already gone, or the copy just made.
 */
final class SendScheduledPushNow
{
    /** @return PushBroadcast the one on its way: the row itself, or the copy */
    public function __invoke(PushBroadcast $broadcast, User $by): PushBroadcast
    {
        return DB::transaction(function () use ($broadcast, $by): PushBroadcast {
            $now = CarbonImmutable::now();
            $guard = (int) config('quiz.push.repeat_guard_minutes');
            $waiting = PushBroadcast::query()->lockForUpdate()->find($broadcast->id);

            if ($waiting === null || $waiting->status !== PushBroadcast::SCHEDULED || $waiting->scheduled_at === null) {
                throw ValidationException::withMessages(['broadcast' => 'Too late: it has already been sent or cancelled.']);
            }

            $justSent = PushBroadcast::query()
                ->where('sent_from_id', $waiting->id)
                ->where('created_at', '>', $now->subMinutes($guard))
                ->exists();

            if ($justSent) {
                throw ValidationException::withMessages([
                    'broadcast' => "It was already sent a moment ago, so it was not sent again. Wait {$guard} minutes to send it once more.",
                ]);
            }

            if (! PushSeries::opens($waiting)) {
                throw ValidationException::withMessages([
                    'broadcast' => 'Not sent: its question group is not live, so a tap would lead nowhere.',
                ]);
            }

            PushSendLimit::hit($by);

            $sending = $waiting;

            if ($waiting->repeat !== null && $waiting->scheduled_at->greaterThan($now->addMinutes($guard))) {
                $sending = $waiting->replicate(['accounts', 'devices', 'delivered', 'failed', 'finished_at', 'note']);
                $sending->fill(['repeat' => null, 'repeat_from' => null, 'repeat_until' => null, 'sent_from_id' => $waiting->id]);
            } else {
                PushSeries::scheduleNext($waiting, $now->max($waiting->scheduled_at));
            }

            // Its time is now, which is what the history shows.
            $sending->fill(['status' => PushBroadcast::QUEUED, 'scheduled_at' => $now, 'sent_by' => $by->id])->save();
            DeliverPushBroadcast::dispatch($sending->id)->afterCommit();

            return $sending;
        }, attempts: 3); // the rate limit's cache rows can deadlock with another sender's
    }
}
