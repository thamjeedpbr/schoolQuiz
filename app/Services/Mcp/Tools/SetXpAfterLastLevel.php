<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Http\Controllers\Admin\SettingsController;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use App\Support\AppSettings;
use Illuminate\Support\Facades\Validator;

/** System -> Settings: what every level past the last one set up costs. */
final class SetXpAfterLastLevel extends Tool
{
    public function name(): string
    {
        return 'set_xp_after_last_level';
    }

    public function title(): string
    {
        return 'Set the XP for levels after the last one';
    }

    public function description(): string
    {
        return 'Levels never run out: past the last level set up in a category, every further level costs this much more XP. One number for all exam categories; get_gamification shows the current one. Lowering it can lift top students for good - levels are never taken back - so confirm the number with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'xp' => ['type' => 'integer', 'minimum' => 10, 'maximum' => 1000000],
        ], ['xp']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('manage-settings');

        $validator = Validator::make(['xp' => $args['xp'] ?? null], ['xp' => SettingsController::LEVEL_ENDLESS_STEP_RULES]);

        if ($validator->fails()) {
            throw new ToolError('Validation failed. Fix these fields and try again.', ['errors' => $validator->errors()->toArray()]);
        }

        $before = AppSettings::levelEndlessStep();
        AppSettings::set(AppSettings::LEVEL_ENDLESS_STEP, (int) $args['xp'], $context->user->id);
        $context->summary = "XP after the last level: {$before} -> ".(int) $args['xp'];

        return ['xp_after_last_level' => AppSettings::levelEndlessStep(), 'before' => $before];
    }
}
