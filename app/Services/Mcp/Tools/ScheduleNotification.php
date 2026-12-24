<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\PushRepeat;
use App\Services\Mcp\McpContext;

/** The Scheduled tab's form. */
final class ScheduleNotification extends NotificationTool
{
    public function name(): string
    {
        return 'schedule_notification';
    }

    public function title(): string
    {
        return 'Schedule a notification';
    }

    public function description(): string
    {
        return 'Sets a push notification to go out to REAL FAMILIES at a later time, once or repeating. It sends by itself at that time, so call it only when the user has clearly asked for this message at this time; if you wrote the wording or are not sure of the time or audience, show them and wait for a yes. It can be stopped until then with cancel_notification. To change one, cancel it and schedule it again. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            ...self::messageProperties(),
            'scheduled_at' => ['type' => 'string', 'description' => 'YYYY-MM-DDTHH:MM, India time, no time zone. The first time, when it repeats.'],
            'repeat' => ['type' => 'string', 'enum' => PushRepeat::values(), 'description' => 'Leave out to send it once.'],
            'repeat_until' => ['type' => 'string', 'description' => 'YYYY-MM-DD, the last day. Left out: until it is cancelled.'],
        ], ['audience', 'scheduled_at']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        return $this->compose($args, 'later', $context);
    }
}
