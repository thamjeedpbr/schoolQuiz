<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\PushBroadcast;
use Illuminate\Notifications\Notification;

/**
 * An announcement an administrator sent from System -> Push notifications.
 *
 * About the account rather than any one child, so `student_id` is null;
 * `student_ids` says which children a tap may open it as. Sent
 * in bulk by DeliverPushBroadcast, which writes the inbox rows itself - this
 * class is the shape of those rows, and the `type` they are filed under.
 */
final class Announcement extends Notification
{
    public function __construct(private readonly PushBroadcast $broadcast) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return self::payload($this->broadcast);
    }

    /**
     * @param  list<int>|null  $studentIds  null: any child on the account
     * @return array<string, mixed>
     */
    public static function payload(PushBroadcast $broadcast, ?array $studentIds = null): array
    {
        return [
            'type' => 'announcement',
            'student_id' => null,
            'student_name' => null,
            'title' => $broadcast->title,
            'body' => $broadcast->body,
            'icon' => null,
            'broadcast_id' => $broadcast->id,
            'destination' => $broadcast->destination->value,
            'destination_id' => $broadcast->destination_id,
            'student_ids' => $studentIds,
        ];
    }
}
