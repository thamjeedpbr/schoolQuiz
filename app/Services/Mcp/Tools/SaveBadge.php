<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Http\Controllers\Admin\BadgeController;
use App\Models\Badge;

final class SaveBadge extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_badge';
    }

    public function title(): string
    {
        return 'Add or change a badge';
    }

    public function description(): string
    {
        return 'Adds a badge, or changes one when `id` is given (only the fields sent). Badges are shared by every exam category. A new one needs code, name_ml, criteria_type and criteria_value, and starts switched OFF unless is_active is true. Students earn it by themselves when they meet the requirement; it cannot be handed out. Its picture is an emoji (`icon`) and, optionally, an uploaded image shown instead of it: `image` (ChatGPT attachment) or `image_url`, or get_upload_link with target badge_image; a new one replaces the old.';
    }

    protected function model(): string
    {
        return Badge::class;
    }

    protected function label(): string
    {
        return 'badge';
    }

    protected function words(): array
    {
        return ['name' => 100, 'description' => 255];
    }

    protected function fields(): array
    {
        return [
            'code' => ['type' => 'string', 'maxLength' => 50, 'description' => 'Short uppercase key, e.g. SUPER_HERO. Unique.'],
            'icon' => ['type' => ['string', 'null'], 'maxLength' => 16, 'description' => 'ONE emoji, e.g. 🏅: shown when there is no uploaded image, and always in older app versions. An uploaded picture goes in `image` / `image_url`, not here.'],
            'criteria_type' => ['type' => 'string', 'enum' => array_keys(BadgeController::CRITERIA_TYPES), 'description' => 'What is counted: '.implode('; ', array_map(fn (string $k, string $v): string => "{$k} = {$v}", array_keys(BadgeController::CRITERIA_TYPES), BadgeController::CRITERIA_TYPES)).'.'],
            'criteria_value' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The number to reach.'],
            'criteria_subject_code' => ['type' => ['string', 'null'], 'description' => 'The subject, for subject_mastery only.'],
            'criteria_after_level' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'Stays locked until this level is finished.'],
            'order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Lower comes first.'],
            'is_active' => ['type' => 'boolean'],
        ];
    }

    protected function defaults(): array
    {
        return ['order' => 0, 'is_active' => false];
    }

    protected function picture(): array
    {
        return ['field' => 'icon_image', 'argument' => 'image', 'collection' => Badge::ICON];
    }
}
