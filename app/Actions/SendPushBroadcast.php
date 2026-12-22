<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Medium;
use App\Jobs\DeliverPushBroadcast;
use App\Models\PushBroadcast;
use App\Models\User;

/**
 * Record an announcement and queue its delivery.
 *
 * The panel returns at once; DeliverPushBroadcast does the fan-out on the
 * queue worker, and the counters on the broadcast fill in as it goes.
 */
final class SendPushBroadcast
{
    /**
     * @param  array<string, string|null>  $title  {"ml": ..., "en": ...}
     * @param  array<string, string|null>  $body
     */
    public function __invoke(
        array $title,
        array $body,
        User $sentBy,
        ?int $gradeId = null,
        ?Medium $medium = null,
        ?User $account = null,
    ): PushBroadcast {
        $broadcast = PushBroadcast::query()->create([
            'title' => array_filter($title, fn (?string $v): bool => $v !== null && $v !== ''),
            'body' => array_filter($body, fn (?string $v): bool => $v !== null && $v !== ''),
            // One account is exactly that account, whatever else was picked.
            'grade_id' => $account === null ? $gradeId : null,
            'medium' => $account === null ? $medium : null,
            'user_id' => $account?->id,
            'sent_by' => $sentBy->id,
            'status' => PushBroadcast::QUEUED,
        ]);

        DeliverPushBroadcast::dispatch($broadcast->id);

        return $broadcast->refresh();
    }
}
