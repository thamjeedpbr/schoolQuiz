<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Medium;
use App\Enums\PlanAudience;
use App\Enums\PushDestination;
use App\Enums\PushRepeat;
use App\Jobs\DeliverPushBroadcast;
use App\Models\PushBroadcast;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Record an announcement, and queue its delivery or leave it for its time.
 *
 * The panel returns at once; DeliverPushBroadcast does the fan-out on the
 * queue worker, and the counters on the broadcast fill in as it goes. One with
 * a `scheduledAt` waits for `push:send-due`.
 */
final class SendPushBroadcast
{
    /**
     * @param  array<string, string|null>  $title  {"ml": ..., "en": ...}
     * @param  array<string, string|null>  $body
     * @param  PushBroadcast|null  $replacing  a scheduled one being edited
     */
    public function __invoke(
        array $title,
        array $body,
        User $sentBy,
        ?int $gradeId = null,
        ?Medium $medium = null,
        ?User $account = null,
        PushDestination $destination = PushDestination::Notifications,
        ?int $destinationId = null,
        ?PlanAudience $planAudience = null,
        ?CarbonImmutable $scheduledAt = null,
        ?PushRepeat $repeat = null,
        ?CarbonImmutable $repeatUntil = null,
        ?PushBroadcast $replacing = null,
    ): PushBroadcast {
        $broadcast = $replacing ?? new PushBroadcast;

        $broadcast->fill([
            ...self::attributes(
                $title, $body, $sentBy, $gradeId, $medium, $account, $destination,
                $destinationId, $planAudience, $scheduledAt, $repeat, $repeatUntil,
            ),
            'status' => $scheduledAt === null ? PushBroadcast::QUEUED : PushBroadcast::SCHEDULED,
        ])->save();

        if ($scheduledAt === null) {
            DeliverPushBroadcast::dispatch($broadcast->id)->afterCommit();
        }

        return $broadcast->refresh();
    }

    /**
     * What is stored for these choices: the message, who it is for and when.
     *
     * @param  array<string, string|null>  $title
     * @param  array<string, string|null>  $body
     * @return array<string, mixed>
     */
    public static function attributes(
        array $title,
        array $body,
        User $sentBy,
        ?int $gradeId = null,
        ?Medium $medium = null,
        ?User $account = null,
        PushDestination $destination = PushDestination::Notifications,
        ?int $destinationId = null,
        ?PlanAudience $planAudience = null,
        ?CarbonImmutable $scheduledAt = null,
        ?PushRepeat $repeat = null,
        ?CarbonImmutable $repeatUntil = null,
    ): array {
        $repeats = $scheduledAt !== null && $repeat !== null;

        return [
            'title' => array_filter($title, fn (?string $v): bool => $v !== null && $v !== ''),
            'body' => array_filter($body, fn (?string $v): bool => $v !== null && $v !== ''),
            'destination' => $destination,
            'destination_id' => $destination === PushDestination::QuestionGroup ? $destinationId : null,
            // One account is exactly that account, whatever else was picked.
            'grade_id' => $account === null ? $gradeId : null,
            'medium' => $account === null ? $medium : null,
            'plan_audience' => $account === null ? $planAudience : null,
            'user_id' => $account?->id,
            'sent_by' => $sentBy->id,
            'scheduled_at' => $scheduledAt,
            'repeat' => $repeats ? $repeat : null,
            'repeat_from' => $repeats ? $scheduledAt : null,
            'repeat_until' => $repeats ? $repeatUntil : null,
        ];
    }
}
