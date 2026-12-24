<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SendScheduledPushNow;
use App\Models\PushBroadcast;
use App\Services\Mcp\McpContext;

/** "Send now" beside a scheduled notification. */
final class SendScheduledNotificationNow extends NotificationTool
{
    public function name(): string
    {
        return 'send_scheduled_notification_now';
    }

    public function title(): string
    {
        return 'Send a scheduled notification now';
    }

    public function description(): string
    {
        return 'Sends one that is waiting for its time (list_notifications) to REAL FAMILIES immediately. It CANNOT be taken back: call it only when the user has clearly asked to send this one now. A one-time notification is then done; a repeating one goes out once now and keeps its schedule. Returns who it went to and how many: tell the user. Never call it again to retry; check list_notifications instead. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema(['id' => ['type' => 'integer', 'description' => 'The scheduled notification.']], ['id']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize(self::ABILITY);
        $this->refuseUnknown($args);

        $waiting = $this->notification($args['id'] ?? null);
        $sent = $this->running(fn (): PushBroadcast => app(SendScheduledPushNow::class)($waiting, $context->user));

        return [
            ...$this->report($sent, $context),
            // A copy went out; or, minutes from its own time, the row itself did
            // and the next one took its place.
            'repeats' => $waiting->repeat === null
                ? 'No. It will not go out again.'
                : 'Yes, '.lcfirst($waiting->repeat->label()).'. Its schedule was not changed (list_notifications).',
        ];
    }
}
