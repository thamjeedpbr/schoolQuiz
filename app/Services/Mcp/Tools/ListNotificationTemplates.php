<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\PushMoment;
use App\Models\PushTemplate;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

final class ListNotificationTemplates extends NotificationTool
{
    public function name(): string
    {
        return 'list_notification_templates';
    }

    public function title(): string
    {
        return 'See the notification templates';
    }

    public function description(): string
    {
        return 'The saved push notification messages, with their ids: words in both languages, the moment each is for, the app screen it opens, and whether it is switched on. Also the best guide to the tone families are used to. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'moment' => ['type' => 'string', 'enum' => PushMoment::values(), 'description' => 'Only the ones for this moment.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize(self::ABILITY);
        $this->refuseUnknown($args);

        $moment = $args['moment'] ?? null;

        if ($moment !== null && ! in_array($moment, PushMoment::values(), true)) {
            throw new ToolError('`moment` must be one of: '.implode(', ', PushMoment::values()).'.');
        }

        return [
            'templates' => PushTemplate::query()->byMoment()
                ->when($moment !== null, fn ($q) => $q->where('moment', $moment))
                ->get()
                ->map(self::presentTemplate(...))->all(),
        ];
    }
}
