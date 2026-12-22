<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Illuminate\Support\Facades\DB;

/**
 * The question group screen's "Add questions" (existing ones, `ids`) and "New
 * question for this group" (`new_questions`), appending in the order given.
 */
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
        return 'Adds questions to a question group (a curated set: passage, video or themed quiz), after the ones already in it: existing ones by id (`ids`, from search_questions), and/or NEW ones written straight into the group (`new_questions`). New questions take the group\'s medium, class, subject and exam category unless they say otherwise, are shown ONLY inside this group unless a question sets is_general true (then also in the general feed), and arrive as unverified drafts; all are validated first, and if any is wrong nothing is saved. Questions must be in the group\'s medium or "any". Group ids from list_lookups (question_groups).';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'group_id' => ['type' => 'integer'],
            'ids' => self::idList('Existing question ids, in the order to add them.'),
            'new_questions' => GroupQuestions::schema('New questions to write into the group, added after `ids`. Same fields as create_questions; the group\'s fields are the defaults.'),
        ], ['group_id']);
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

        $hasIds = ($args['ids'] ?? []) !== [];
        $hasNew = ($args['new_questions'] ?? []) !== [];

        if (! $hasIds && ! $hasNew) {
            throw new ToolError('Send `ids` (existing questions), `new_questions` (new ones), or both.');
        }

        $ids = $hasIds ? $this->ids($args) : [];
        $questions = Question::query()->whereIn('id', $ids)->get(['id', 'medium'])->keyBy('id');
        $wrongMedium = $questions->filter(fn (Question $q): bool => $q->medium !== null && $q->medium !== $group->medium)->keys()->all();

        if ($wrongMedium !== []) {
            throw new ToolError(
                "The group is in medium \"{$group->medium->value}\"; these questions are not: #".implode(', #', $wrongMedium).'.',
            );
        }

        $new = GroupQuestions::check($args['new_questions'] ?? null, [
            'medium' => $group->medium,
            'grade_id' => $group->grade_id,
            'subject_id' => $group->subject_id,
            'exam_category_id' => $group->exam_category_id,
        ], $context, $this);

        [$added, $newIds] = DB::transaction(function () use ($group, $ids, $questions, $new, $context): array {
            $next = (int) $group->questions()->max('question_group_question.order') + 1;
            $pivot = [];

            foreach (array_values(array_intersect($ids, $questions->keys()->all())) as $i => $id) {
                $pivot[$id] = ['order' => $next + $i];
            }

            $group->questions()->syncWithoutDetaching($pivot);

            return [array_keys($pivot), GroupQuestions::save($group, $new, $context)];
        });

        $context->summary = "group #{$group->id} + #".implode(', #', [...$added, ...$newIds] ?: [0]);

        return [
            'group' => ['id' => $group->id, 'name' => $group->name],
            'added' => $added,
            'not_found' => array_values(array_diff($ids, $questions->keys()->all())),
            'new_questions' => GroupQuestions::presented($newIds),
            'questions_in_group' => $group->questions()->count(),
        ];
    }
}
