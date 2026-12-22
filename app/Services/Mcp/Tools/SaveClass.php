<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Grade;

final class SaveClass extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_class';
    }

    public function title(): string
    {
        return 'Add or change a class';
    }

    public function description(): string
    {
        return 'Adds a school class, or changes one when `id` is given (only the fields sent). Classes are shared by every exam category; which classes a category covers is set with save_exam_category. Switching a class off affects every student in it - confirm with the user first.';
    }

    protected function model(): string
    {
        return Grade::class;
    }

    protected function label(): string
    {
        return 'class';
    }

    protected function words(): array
    {
        return ['name' => 100];
    }

    protected function fields(): array
    {
        return [
            'number' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'The class number, 1-12. Unique.'],
            'is_active' => ['type' => 'boolean'],
        ];
    }

    protected function defaults(): array
    {
        return ['is_active' => true];
    }
}
