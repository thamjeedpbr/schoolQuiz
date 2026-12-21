<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/** The group screen's "remove from group" - the questions themselves are untouched. */
final class RemoveQuestionsFromGroup extends Tool
{
    public function name(): string
    {
        return 'remove_questions_from_group';
    }

    public function title(): string
    {
        return 'Remove questions from a question group';
    }

    public function description(): string
    {
        return 'Takes questions out of a group. The questions stay in the bank unchanged (a group-only question, is_general false, is then served nowhere until it is put in a group or made general).';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'group_id' => ['type' => 'integer'],
            'ids' => self::idList('Question ids.'),
        ], ['group_id', 'ids']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('create', Question::class);

        $group = QuestionGroup::query()->find((int) ($args['group_id'] ?? 0))
            ?? throw new ToolError('That question group does not exist.');

        $removed = $group->questions()->detach($this->ids($args));
        $group->touch();
        $context->summary = "group #{$group->id} - {$removed} question(s) removed";

        return ['removed' => $removed, 'questions_in_group' => $group->questions()->count()];
    }
}
