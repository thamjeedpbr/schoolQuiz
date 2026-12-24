<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\CancelPushBroadcast;
use App\Models\PushBroadcast;
use App\Services\Mcp\McpContext;

final class CancelNotification extends NotificationTool
{
    public function name(): string
    {
        return 'cancel_notification';
    }

    public function title(): string
    {
        return 'Cancel a scheduled notification';
    }

    public function description(): string
    {
        return 'Stops a notification that is still waiting for its time (list_notifications). Cancelling a repeating one ends the whole series: say so first. One that has gone out cannot be called back. Administrators only.';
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

        $broadcast = $this->running(
            fn (): PushBroadcast => app(CancelPushBroadcast::class)($this->notification($args['id'] ?? null)),
        );
        $context->summary = "notification #{$broadcast->id} cancelled";

        return [
            'result' => $broadcast->repeat === null ? 'Cancelled. It will not be sent.' : 'Cancelled. It will not be sent again.',
            'notification' => self::present($broadcast),
        ];
    }
}
