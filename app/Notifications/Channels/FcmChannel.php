<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Jobs\SendPushNotification;
use App\Models\User;
use App\Services\Push\PushMessage;
use Illuminate\Notifications\Notification;

/**
 * Sends an inbox notification to the account's phones and browsers as well.
 *
 * Runs after the database channel, so the push carries the inbox row's id and
 * a tap can open (and mark read) the very entry. The send itself is queued.
 */
final class FcmChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toArray')) {
            return;
        }

        $deviceIds = $notifiable->deviceTokens()
            ->whereIn('platform', config('quiz.push.platforms'))
            ->pluck('id')
            ->all();

        if ($deviceIds === []) {
            return;
        }

        /** @var array<string, mixed> $payload */
        $payload = $notification->toArray($notifiable);

        SendPushNotification::dispatch(
            array_values(array_map('intval', $deviceIds)),
            (array) ($payload['title'] ?? []),
            (array) ($payload['body'] ?? []),
            PushMessage::data($payload, $notification->id),
        );
    }
}
