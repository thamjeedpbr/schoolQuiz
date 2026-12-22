<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\Subject;
use App\Models\Topic;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;
use Illuminate\Support\Facades\Validator;

/** A topic under a subject - the Topics screen's "Add", same rules. */
final class CreateTopic extends Tool
{
    public function name(): string
    {
        return 'create_topic';
    }

    public function title(): string
    {
        return 'Add a topic';
    }

    public function description(): string
    {
        return 'Adds a topic under a subject (optionally for one class). Check list_lookups topics first: if one with the same name exists, the existing topic is returned instead of a duplicate.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'subject_id' => ['type' => 'integer'],
            'grade_id' => ['type' => ['integer', 'null']],
            'parent_id' => ['type' => ['integer', 'null'], 'description' => 'Parent topic, for a sub-topic.'],
            'name_ml' => ['type' => 'string', 'maxLength' => 150, 'description' => 'Malayalam name (required).'],
            'name_en' => ['type' => 'string', 'maxLength' => 150],
        ], ['subject_id', 'name_ml']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('create', Question::class);

        $input = [
            'subject_id' => $args['subject_id'] ?? null,
            'grade_id' => $args['grade_id'] ?? null,
            'parent_id' => $args['parent_id'] ?? null,
            'name' => array_filter(['ml' => $args['name_ml'] ?? null, 'en' => $args['name_en'] ?? null], fn ($v) => is_string($v) && trim($v) !== ''),
        ];

        // The Topics screen's rules (TopicController::rules).
        $validator = Validator::make($input, [
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'grade_id' => ['nullable', 'integer', 'exists:grades,id'],
            'parent_id' => ['nullable', 'integer', 'exists:topics,id'],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:150'],
            'name.en' => ['nullable', 'string', 'max:150'],
        ]);

        if ($validator->fails()) {
            throw new ToolError('Validation failed. Fix these fields and try again.', ['errors' => $validator->errors()->toArray()]);
        }

        $existing = Topic::query()
            ->where('subject_id', (int) $input['subject_id'])
            ->whereTranslation('name', trim((string) $input['name']['ml']), 'ml')
            ->first();

        if ($existing !== null) {
            return ['topic' => ['id' => $existing->id, 'name' => $existing->name, ...QuestionPresenter::stamps($existing)], 'created' => false];
        }

        // A topic is in its subject's exam category.
        $topic = Topic::query()->create([
            ...$input,
            'exam_category_id' => Subject::query()->whereKey((int) $input['subject_id'])->value('exam_category_id'),
            'is_active' => true,
        ]);
        $context->summary = "topic #{$topic->id}";

        return ['topic' => ['id' => $topic->id, 'name' => $topic->name, ...QuestionPresenter::stamps($topic->refresh())], 'created' => true];
    }
}
