<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\PushBroadcast;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use App\Support\PushCredentials;

/** The Scheduled and Sent tabs. */
final class ListNotifications extends NotificationTool
{
    private const PER_PAGE = 20;

    public function name(): string
    {
        return 'list_notifications';
    }

    public function title(): string
    {
        return 'See scheduled and sent notifications';
    }

    public function description(): string
    {
        return 'The push notifications written by administrators. `scheduled`: waiting for their time, soonest first, with the ids send_scheduled_notification_now and cancel_notification take. `sent`: what went out, was cancelled or was skipped (with why), newest first, and how many families and phones it reached. The daily quiz reminder is not here: see get_gamification_settings. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'show' => ['type' => 'string', 'enum' => ['scheduled', 'sent'], 'description' => 'Default: scheduled.'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'description' => self::PER_PAGE.' a page.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize(self::ABILITY);
        $this->refuseUnknown($args);

        $show = $args['show'] ?? 'scheduled';

        if (! in_array($show, ['scheduled', 'sent'], true)) {
            throw new ToolError('`show` must be scheduled or sent.');
        }

        $query = PushBroadcast::query()->with(['grade', 'account', 'sender', 'questionGroup']);

        $show === 'scheduled'
            ? $query->where('status', PushBroadcast::SCHEDULED)->orderBy('scheduled_at')->orderBy('id')
            : $query->where('status', '!=', PushBroadcast::SCHEDULED)->latest('id');

        $page = $query->paginate(self::PER_PAGE, page: max(1, (int) ($args['page'] ?? 1)));

        return [
            'firebase_connected' => PushCredentials::ready(),
            'notifications' => array_map(self::present(...), $page->items()),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }
}
