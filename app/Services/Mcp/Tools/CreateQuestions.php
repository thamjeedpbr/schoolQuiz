<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SaveQuestion;
use App\Http\Requests\Admin\StoreQuestionRequest;
use App\Models\Question;
use App\Services\Mcp\ImageAttacher;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;

/**
 * Adds questions the way the panel's bulk add does: shared `defaults` once, then
 * one question after another, each validated and saved on its own - a slip on
 * question twelve costs question twelve, not the eleven before it.
 *
 * Everything arrives as a DRAFT and unverified, like an Excel import or an AI
 * draft: a person checks it and publishes it.
 */
final class CreateQuestions extends Tool
{
    public function __construct(
        private readonly SaveQuestion $save,
        private readonly ImageAttacher $attach,
    ) {}

    public function name(): string
    {
        return 'create_questions';
    }

    public function title(): string
    {
        return 'Add questions';
    }

    public function description(): string
    {
        $max = (int) config('mcp.max_questions_per_call');

        return "Adds 1-{$max} questions to the bank as unverified drafts (students never see them until verified and published). Put what they share (subject_id, grade_id, medium, difficulty, type, topic_id, …) in `defaults`; each item in `questions` overrides it. Each question is validated and saved separately: the reply lists the ids created and, for any that failed, the index and the field errors to fix. Look up ids with list_lookups first, and check search_questions for duplicates. A question's picture goes with it as `image_url` (an https link); one the user attached or has on their device is added afterwards, with set_question_image or get_upload_link.";
    }

    public function inputSchema(): array
    {
        $fields = QuestionFields::properties();

        return self::schema([
            'defaults' => ['type' => 'object', 'properties' => $fields, 'description' => 'Fields every question shares.'],
            'questions' => [
                'type' => 'array',
                'minItems' => 1,
                'maxItems' => (int) config('mcp.max_questions_per_call'),
                'items' => ['type' => 'object', 'properties' => QuestionFields::forNew()],
            ],
        ], ['questions']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('create', Question::class);

        $questions = $args['questions'] ?? null;
        $max = (int) config('mcp.max_questions_per_call');

        if (! is_array($questions) || $questions === [] || ! array_is_list($questions)) {
            throw new ToolError('`questions` must be a non-empty list.');
        }

        if (count($questions) > $max) {
            throw new ToolError("At most {$max} questions per call - send the rest in another call.");
        }

        $defaults = is_array($args['defaults'] ?? null) ? $args['defaults'] : [];
        $created = [];
        $failed = [];

        foreach ($questions as $index => $item) {
            try {
                if (! is_array($item)) {
                    throw new ToolError('Each question must be an object.');
                }

                $data = $this->validateWith(
                    StoreQuestionRequest::class,
                    QuestionFields::toFormInput([...$defaults, ...array_diff_key($item, ['image_url' => true])]),
                    $context,
                );

                $picture = $this->newQuestionPicture($item);
                $question = $this->save->create($data, $context->user->id);

                if ($picture !== null) {
                    $this->attach->questionImage($question, $picture);
                }

                if (($data['question_group_id'] ?? null) !== null) {
                    $question->groups()->syncWithoutDetaching([(int) $data['question_group_id']]);
                }

                $created[] = QuestionPresenter::summary($question->load(['grade', 'subject']));
            } catch (ToolError $e) {
                $failed[] = ['index' => $index, 'message' => $e->getMessage(), ...$e->details];
            }
        }

        $context->summary = 'created '.count($created).' question(s)'
            .($created === [] ? '' : ': #'.implode(', #', array_column($created, 'id')))
            .($failed === [] ? '' : ', '.count($failed).' failed');

        return [
            'created' => $created,
            'failed' => $failed,
            'note' => 'New questions are unverified drafts. Verify them (verify_questions) and publish them (set_question_status) when a person has checked them.',
        ];
    }
}
