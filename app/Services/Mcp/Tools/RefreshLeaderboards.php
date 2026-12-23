<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\LeaderboardRefreshGroup;
use App\Services\Mcp\GamificationSettings;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use App\Services\Ranking\LeaderboardRefresher;

/** System -> Settings -> Leaderboards -> "Refresh now". */
final class RefreshLeaderboards extends Tool
{
    public function __construct(
        private readonly LeaderboardRefresher $refresher,
        private readonly GamificationSettings $settings,
    ) {}

    public function name(): string
    {
        return 'refresh_leaderboards';
    }

    public function title(): string
    {
        return 'Rebuild leaderboards now';
    }

    public function description(): string
    {
        return 'Asks for one group of leaderboards to be rebuilt now instead of at its next turn. The server\'s scheduler picks it up within a minute; check last_rebuilt with get_gamification_settings. Nobody\'s points change. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'group' => [
                'type' => 'string',
                'enum' => LeaderboardRefreshGroup::values(),
                'description' => implode('; ', array_map(fn (LeaderboardRefreshGroup $g): string => "{$g->value} = {$g->label()}", LeaderboardRefreshGroup::cases())).'.',
            ],
        ], ['group']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('manage-settings');
        $this->refuseUnknown($args);

        $asked = $args['group'] ?? null;
        $group = (is_string($asked) ? LeaderboardRefreshGroup::tryFrom($asked) : null)
            ?? throw new ToolError('`group` must be one of: '.implode(', ', LeaderboardRefreshGroup::values()).'.');

        $this->refresher->request($group);
        $context->summary = "leaderboards: rebuild asked for {$group->value}";

        return [
            'status' => $group->label().' will be rebuilt within a minute.',
            'leaderboards' => $this->settings->leaderboards(),
        ];
    }
}
