<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Level;

final class SaveLevel extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_level';
    }

    public function title(): string
    {
        return 'Add or change a level';
    }

    public function description(): string
    {
        return 'Adds a level to an exam category\'s ladder, or changes one when `id` is given (only the fields sent). A new one needs level_number, xp_required and title_ml. xp_required must be above every lower level and below every higher one; to raise several, start from the highest, to lower several, from the lowest. Lowering a threshold can lift students for good - levels are never taken back - so confirm the numbers with the user. Read the ladder with get_gamification first.';
    }

    protected function model(): string
    {
        return Level::class;
    }

    protected function label(): string
    {
        return 'level';
    }

    protected function words(): array
    {
        return ['title' => 100];
    }

    protected function fields(): array
    {
        return [
            'level_number' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Unique within the exam category.'],
            'xp_required' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Total XP at which the level opens.'],
        ];
    }
}
