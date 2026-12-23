<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\GamificationSettings;
use App\Services\Mcp\McpContext;
use App\Support\AppSettings;

final class GetGamificationSettings extends Tool
{
    public function __construct(private readonly GamificationSettings $settings) {}

    public function name(): string
    {
        return 'get_gamification_settings';
    }

    public function title(): string
    {
        return 'See the gamification settings';
    }

    public function description(): string
    {
        return 'The site-wide gamification switches: answer explanations, ranking certificates and how far down they go, how often each group of leaderboards is rebuilt (and when it last was), the XP for levels after the last one, and the daily quiz reminder with its time and wording. Read it before save_gamification_settings or save_daily_quiz_reminder. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema([]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('manage-settings');
        $this->refuseUnknown($args);

        return [
            'settings' => $this->settings->values(),
            'xp_after_last_level' => AppSettings::levelEndlessStep(),
            'leaderboards' => $this->settings->leaderboards(),
            'daily_quiz_reminder' => $this->settings->reminder(),
        ];
    }
}
