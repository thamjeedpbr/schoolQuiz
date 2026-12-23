<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\RewardType;
use App\Models\Reward;

final class SaveReward extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_reward';
    }

    public function title(): string
    {
        return 'Add or change a reward';
    }

    public function description(): string
    {
        return 'Adds a reward, or changes one when `id` is given (only the fields sent). Rewards pay coins only, never points or XP. daily_login rewards are the daily run: one per day_index, 1, 2, 3… with no gaps, and the run restarts after the last active one, so adding or switching off a day changes its length for every student. A new one needs type and coins and starts switched OFF unless is_active is true. Its picture is optional: `image` (ChatGPT attachment) or `image_url`, or get_upload_link with target reward_image; a new one replaces the old.';
    }

    protected function model(): string
    {
        return Reward::class;
    }

    protected function label(): string
    {
        return 'reward';
    }

    protected function words(): array
    {
        return ['name' => 100];
    }

    protected function fields(): array
    {
        return [
            'type' => ['type' => 'string', 'enum' => array_column(RewardType::cases(), 'value')],
            'day_index' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 31, 'description' => 'The day of the daily run, 1-31.'],
            'coins' => ['type' => 'integer', 'minimum' => 0],
            'is_active' => ['type' => 'boolean'],
        ];
    }

    protected function defaults(): array
    {
        return ['is_active' => false];
    }

    protected function picture(): array
    {
        return ['field' => 'icon_image', 'argument' => 'image', 'collection' => Reward::ICON];
    }
}
