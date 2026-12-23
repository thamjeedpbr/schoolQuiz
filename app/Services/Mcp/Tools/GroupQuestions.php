<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SaveQuestion;
use App\Enums\Medium;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\ImageAttacher;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;
use Illuminate\Http\UploadedFile;

/**
 * New questions written straight into a group - the MCP twin of the panel's
 * "New question for this group" (QuestionController::create with `?group=`).
 *
 * Each question takes the group's medium, class, subject and exam tag unless
 * it says otherwise, and is GROUP-ONLY (`is_general` false) unless it sets
 * `is_general: true` to be served in the general feed as well. They arrive as
 * unverified drafts, like every question an assistant writes.
 *
 * All of them are validated before any is saved (check()), so a group is never
 * left half-filled by one bad question; save() then writes them and appends
 * them to the group in the order given.
 */
final class GroupQuestions
{
    /**
     * The `questions` / `new_questions` schema.
     *
     * @return array<string, mixed>
     */
    public static function schema(string $description): array
    {
        $fields = QuestionFields::forNew();
        unset($fields['question_group_id']);

        $fields['is_general'] = [
            'type' => 'boolean',
            'description' => 'Default FALSE here: shown only inside this group. true = also served in the general feed.',
        ];

        return [
            'type' => 'array',
            'maxItems' => (int) config('mcp.max_questions_per_call'),
            'description' => $description,
            'items' => ['type' => 'object', 'properties' => $fields],
        ];
    }

    /**
     * Validates every question against the panel's StoreQuestionRequest, with
     * the group's fields as defaults. Throws once, listing every failure.
     *
     * @param  array<string, mixed>  $group  medium, grade_id, subject_id, exam_category_id
     * @return list<array{data: array<string, mixed>, picture: UploadedFile|null}>
     *
     * @throws ToolError
     */
    public static function check(mixed $questions, array $group, McpContext $context, Tool $tool): array
    {
        if ($questions === null || $questions === []) {
            return [];
        }

        $max = (int) config('mcp.max_questions_per_call');

        if (! is_array($questions) || ! array_is_list($questions)) {
            throw new ToolError('New questions must be a list.');
        }

        if (count($questions) > $max) {
            throw new ToolError("At most {$max} new questions per call - add the rest with add_questions_to_group.");
        }

        $medium = ($group['medium'] ?? null) instanceof Medium ? $group['medium']->value : (string) ($group['medium'] ?? '');

        if ($medium === '') {
            throw new ToolError('Give the group a medium ("ml" or "en") - its questions are written in it.');
        }
        $defaults = array_filter([
            'medium' => $medium,
            'grade_id' => $group['grade_id'] ?? null,
            'subject_id' => $group['subject_id'] ?? null,
            'exam_category_id' => $group['exam_category_id'] ?? null,
        ], fn (mixed $v): bool => $v !== null);

        $valid = [];
        $failed = [];

        foreach ($questions as $index => $item) {
            try {
                if (! is_array($item)) {
                    throw new ToolError('Each question must be an object.');
                }

                unset($item['question_group_id']);
                $input = QuestionFields::toFormInput(['is_general' => false, ...$defaults, ...array_diff_key($item, ['image_url' => true])]);

                // A group and its questions share one medium; null ("any") suits both.
                if (($input['medium'] ?? null) !== null && $input['medium'] !== $medium) {
                    throw new ToolError("The group is in medium \"{$medium}\"; this question must be too (or \"any\").");
                }

                $valid[] = ['data' => $tool->validateQuestion($input, $context), 'picture' => $tool->newQuestionPicture($item)];
            } catch (ToolError $e) {
                $failed[] = ['index' => $index, 'message' => $e->getMessage(), ...$e->details];
            }
        }

        if ($failed !== []) {
            throw new ToolError('Nothing was saved: fix these questions and send the whole call again.', ['failed' => $failed]);
        }

        return $valid;
    }

    /**
     * Saves checked questions and appends them to the group, in order.
     *
     * @param  list<array{data: array<string, mixed>, picture: UploadedFile|null}>  $validated
     * @return list<int> the new question ids
     */
    public static function save(QuestionGroup $group, array $validated, McpContext $context): array
    {
        if ($validated === []) {
            return [];
        }

        $save = app(SaveQuestion::class);
        $next = (int) $group->questions()->max('question_group_question.order') + 1;
        $ids = [];

        foreach ($validated as $i => ['data' => $data, 'picture' => $picture]) {
            unset($data['question_group_id']);
            $question = $save->create($data, $context->user->id);
            $group->questions()->syncWithoutDetaching([$question->id => ['order' => $next + $i]]);

            if ($picture !== null) {
                app(ImageAttacher::class)->questionImage($question, $picture);
            }

            $ids[] = $question->id;
        }

        return $ids;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public static function presented(array $ids): array
    {
        return Question::query()->with(['grade', 'subject'])->whereIn('id', $ids)->orderBy('id')->get()
            ->map(fn (Question $q): array => [
                ...QuestionPresenter::summary($q),
                'is_general' => (bool) $q->is_general,
            ])->values()->all();
    }
}
