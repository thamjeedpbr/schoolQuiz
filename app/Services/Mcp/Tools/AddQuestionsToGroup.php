<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/** The question group screen's "Add questions", appending in the order given. */
final class AddQuestionsToGroup extends Tool
{
    public function name(): string
    {
        return 'add_questions_to_group';
    }

    public function title(): string
    {
        return 'Add questions to a question group';
    }

    public function description(): string
    {
        return 'Adds existing questions to a question group (a curated set: passage, video or themed quiz), after the ones already in it. Questions must be in the group\'s medium or "any". Ids from list_lookups (question_groups) and search_questions.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'group_id' => ['type' => 'integer'],
            'ids' => self::idList('Question ids, in the order to add them.'),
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

        $ids = $this->ids($args);
        $questions = Question::query()->whereIn('id', $ids)->get(['id', 'medium'])->keyBy('id');
        $wrongMedium = $questions->filter(fn (Question $q): bool => $q->medium !== null && $q->medium !== $group->medium)->keys()->all();

        if ($wrongMedium !== []) {
            throw new ToolError(
                "The group is in medium \"{$group->medium->value}\"; these questions are not: #".implode(', #', $wrongMedium).'.',
            );
        }

        $next = (int) $group->questions()->max('question_group_question.order') + 1;
        $pivot = [];

        foreach (array_values(array_intersect($ids, $questions->keys()->all())) as $i => $id) {
            $pivot[$id] = ['order' => $next + $i];
        }

        $group->questions()->syncWithoutDetaching($pivot);
        $context->summary = "group #{$group->id} + #".implode(', #', array_keys($pivot) ?: [0]);

        return [
            'group' => ['id' => $group->id, 'name' => $group->name],
            'added' => array_keys($pivot),
            'not_found' => array_values(array_diff($ids, $questions->keys()->all())),
            'questions_in_group' => $group->questions()->count(),
        ];
    }
}
