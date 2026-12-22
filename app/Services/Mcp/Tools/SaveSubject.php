<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Subject;

final class SaveSubject extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_subject';
    }

    public function title(): string
    {
        return 'Add or change a subject';
    }

    public function description(): string
    {
        return 'Adds a subject to an exam category, or changes one when `id` is given (only the fields sent). A new one needs `code` and `name_ml`. Its picture is optional: send it in `icon` (ChatGPT attachment) or `icon_url`, or use get_upload_link with target subject_icon.';
    }

    protected function model(): string
    {
        return Subject::class;
    }

    protected function label(): string
    {
        return 'subject';
    }

    protected function words(): array
    {
        return ['name' => 100];
    }

    protected function fields(): array
    {
        return [
            'code' => ['type' => 'string', 'maxLength' => 30, 'description' => 'Short uppercase key, e.g. MATHS. Unique within the exam category.'],
            'order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Lower comes first.'],
            'is_active' => ['type' => 'boolean', 'description' => 'Off hides the subject from students.'],
            'in_timed_quiz' => ['type' => 'boolean', 'description' => 'Whether students can pick it for a Timed Quiz.'],
        ];
    }

    protected function defaults(): array
    {
        return ['order' => 0, 'is_active' => true, 'in_timed_quiz' => true];
    }

    protected function picture(): array
    {
        return ['field' => 'icon_image', 'argument' => 'icon', 'collection' => Subject::ICON];
    }
}
