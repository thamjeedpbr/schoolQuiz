<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\ExamCategory;

final class SaveExamCategory extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_exam_category';
    }

    public function title(): string
    {
        return 'Add or change an exam category';
    }

    public function description(): string
    {
        return 'Adds an exam category (LSS, USS, PSC…), or changes one when `id` is given (only the fields sent). Each is a separate track with its own questions, subjects, levels, banners and leaderboards. `grades` is the COMPLETE list of class ids it covers and decides which students are in it: changing it, `order`, `uses_grades` or `is_active` can move students to another category, with separate points and boards. Tell the user that and get a clear yes first. A new one starts switched off and unpublished unless told otherwise.';
    }

    protected function model(): string
    {
        return ExamCategory::class;
    }

    protected function label(): string
    {
        return 'exam category';
    }

    protected function words(): array
    {
        return ['name' => 100, 'description' => 500];
    }

    protected function fields(): array
    {
        return [
            'code' => ['type' => 'string', 'maxLength' => 30, 'description' => 'Short uppercase key, e.g. LSS. Unique.'],
            'short_name' => ['type' => ['string', 'null'], 'maxLength' => 30],
            'order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Lowest wins when a class belongs to more than one category. The lowest active one is the default category.'],
            'is_active' => ['type' => 'boolean', 'description' => 'Whether it can be used at all.'],
            'is_published' => ['type' => 'boolean', 'description' => 'On: students can choose it when registering. Off: shown as coming soon.'],
            'in_timed_quiz' => ['type' => 'boolean', 'description' => 'Whether students can pick it for a Timed Quiz.'],
            'uses_grades' => ['type' => 'boolean', 'description' => 'On for school exams (a student has a class). Off for exams with no class (PSC, CAT); no classes are then ticked.'],
            'grades' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Class ids (list_lookups grades), the full list - it replaces the current one.'],
        ];
    }

    protected function defaults(): array
    {
        return ['is_active' => false, 'is_published' => false, 'in_timed_quiz' => true, 'uses_grades' => true];
    }

    /** It can move students off the board they are on, so clients ask first. */
    public function destructive(): bool
    {
        return true;
    }

    protected function prepare(array $input): array
    {
        // A new category goes last unless placed: at 0 it would tie with, or
        // become, the default category every untagged row belongs to.
        $input['order'] ??= (int) ExamCategory::query()->max('order') + 1;

        return $input;
    }
}
