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
        return 'Changes the fields you send on a question group; the rest stay as they are. A new icon REPLACES the old one. New photos are ADDED after the ones already there: to replace a photo, send the new one together with the old one\'s id in `remove_photo_ids` (ids from get_question_group), or it will show both. Setting is_active true makes it visible to students. Confirm with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'id' => ['type' => 'integer'],
            ...GroupFields::properties(),
            ...GroupFields::pictureProperties(),
            'remove_photo_ids' => self::idList('Photos to take off, by id from get_question_group. With new photos in the same call, this replaces them.', QuestionGroup::MAX_PHOTOS),
            'remove_icon' => ['type' => 'boolean', 'description' => 'Take the current icon off.'],
        ], ['id']);
    }

    public function handle(array $args, McpContext $context): array
    {
        $this->refuseUnknown($args);

        $group = QuestionGroup::query()->find((int) ($args['id'] ?? 0))
            ?? throw new ToolError('That question group does not exist.');

        $removeIcon = (bool) ($args['remove_icon'] ?? false);

        if ($removeIcon && (($args['icon'] ?? null) !== null || ($args['icon_url'] ?? null) !== null)) {
            throw new ToolError('Send a new icon, or remove the current one - not both. A new icon replaces the old by itself.');
        }

        $removing = ($args['remove_photo_ids'] ?? []) === [] ? [] : $this->ids($args, 'remove_photo_ids');
        $photos = $group->getMedia(QuestionGroup::PHOTOS)->whereIn('id', $removing);
        $unknown = array_diff($removing, $photos->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        if ($unknown !== []) {
            throw new ToolError('These photos are not on this group: #'.implode(', #', $unknown).'. Ids are in get_question_group. Nothing was changed.');
        }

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

        $group = $this->persist([...$current, ...$this->fields($args)], $args, $context, $group, $removing);

        // Only once the new pictures are in: a refused one must not cost the old.
        $photos->each->delete();

        if ($removeIcon) {
            $group->clearMediaCollection(QuestionGroup::ICON);
        }

        if ($removing !== [] || $removeIcon) {
            $group->touch();
            $group = $group->fresh(GroupPresenter::RELATIONS) ?? $group;
        }

        $context->summary = "group #{$group->id} updated"
            .($removing === [] ? '' : ', photo(s) #'.implode(', #', $removing).' removed')
            .($removeIcon ? ', icon removed' : '');

        return GroupPresenter::full($group);
    }
}
