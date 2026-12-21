<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\QuestionGroup;
use App\Services\Mcp\GroupPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Carbon\CarbonInterface;

final class UpdateQuestionGroup extends SaveGroupTool
{
    public function name(): string
    {
        return 'update_question_group';
    }

    public function title(): string
    {
        return 'Edit a question group';
    }

    public function description(): string
    {
        return 'Changes the fields you send on a question group; the rest stay as they are. Photos and icon sent here are ADDED (photos) or REPLACE the icon; remove a photo with remove_question_group_photo. Setting is_active true makes it visible to students. Confirm with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema(['id' => ['type' => 'integer'], ...GroupFields::properties(), ...GroupFields::pictureProperties()], ['id']);
    }

    public function handle(array $args, McpContext $context): array
    {
        $group = QuestionGroup::query()->find((int) ($args['id'] ?? 0))
            ?? throw new ToolError('That question group does not exist.');

        // Start from what the group is, so the form's required fields hold.
        $current = [];

        foreach (GroupFields::COLUMNS as $column) {
            $value = $group->getAttribute($column);
            $current[$column] = match (true) {
                $value instanceof \BackedEnum => $value->value,
                $value instanceof CarbonInterface => $value->format('Y-m-d H:i:s'),
                default => $value,
            };
        }

        $group = $this->persist([...$current, ...$this->fields($args)], $args, $context, $group);
        $context->summary = "group #{$group->id} updated";

        return GroupPresenter::full($group);
    }
}
