<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\PushBroadcast;
use Illuminate\Validation\ValidationException;

/** Stops a scheduled announcement, and with it the rest of its series. */
final class CancelPushBroadcast
{
    public function __invoke(PushBroadcast $broadcast): PushBroadcast
    {
        // In one statement, so it cannot be cancelled and sent at the same moment.
        $cancelled = PushBroadcast::query()
            ->whereKey($broadcast->id)
            ->where('status', PushBroadcast::SCHEDULED)
            ->update(['status' => PushBroadcast::CANCELLED, 'finished_at' => now()]);

        if ($cancelled !== 1) {
            throw ValidationException::withMessages(['broadcast' => 'Too late: it has already been sent or cancelled.']);
        }

        return $broadcast->refresh();
    }
}
