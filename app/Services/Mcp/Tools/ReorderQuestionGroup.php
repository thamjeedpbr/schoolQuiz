<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Illuminate\Support\Facades\DB;

/** The group screen's order column, sent as the whole list in its new order. */
final class ReorderQuestionGroup extends Tool
{
    /** The panel's highest position is 999. */
    private const MAX = 1000;

    public function name(): string
    {
        return 'reorder_question_group';
    }

    public function title(): string
    {
        return 'Reorder the questions in a group';
    }

    public function description(): string
    {
        return 'Sets the order students get a group\'s questions in. Send EVERY question id of the group, in the new order (get_question_group lists them); a list that misses one or adds one is refused.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'group_id' => ['type' => 'integer'],
            'ids' => self::idList('All the group\'s question ids, first to last.', self::MAX),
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

        $ids = $this->ids($args, max: self::MAX);
        $current = $group->questions()->pluck('questions.id')->map(intval(...))->all();
        $missing = array_values(array_diff($current, $ids));
        $extra = array_values(array_diff($ids, $current));

        if ($missing !== [] || $extra !== []) {
            throw new ToolError('Send every question of the group exactly once.', ['missing' => $missing, 'not_in_group' => $extra]);
        }

        DB::transaction(function () use ($group, $ids): void {
            foreach ($ids as $position => $id) {
                $group->questions()->updateExistingPivot($id, ['order' => $position]);
            }

            $group->touch();
        });

        $context->summary = "group #{$group->id} reordered";

        return ['group_id' => $group->id, 'order' => $group->questions()->pluck('questions.id')->all()];
    }
}
