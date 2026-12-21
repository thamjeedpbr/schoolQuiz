<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/** The group form's "remove photo" (or icon). */
final class RemoveQuestionGroupPhoto extends Tool
{
    public function name(): string
    {
        return 'remove_question_group_photo';
    }

    public function title(): string
    {
        return 'Remove a photo from a question group';
    }

    public function description(): string
    {
        return 'Deletes one photo (by its id from get_question_group) from a group, or the icon with `icon: true`. Confirm with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'group_id' => ['type' => 'integer'],
            'photo_id' => ['type' => 'integer'],
            'icon' => ['type' => 'boolean', 'description' => 'Remove the icon instead.'],
        ], ['group_id']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('create', Question::class);

        $group = QuestionGroup::query()->find((int) ($args['group_id'] ?? 0))
            ?? throw new ToolError('That question group does not exist.');

        if ((bool) ($args['icon'] ?? false)) {
            $group->clearMediaCollection(QuestionGroup::ICON);
            $group->touch();
            $context->summary = "group #{$group->id} icon removed";

            return ['removed' => 'icon'];
        }

        $media = $group->getMedia(QuestionGroup::PHOTOS)->firstWhere('id', (int) ($args['photo_id'] ?? 0))
            ?? throw new ToolError('That photo is not on this group. Ids are in get_question_group.');

        $media->delete();
        $group->touch();
        $context->summary = "group #{$group->id} photo #{$args['photo_id']} removed";

        return ['removed' => (int) $args['photo_id'], 'photos_left' => $group->load('media')->getMedia(QuestionGroup::PHOTOS)->count()];
    }
}
