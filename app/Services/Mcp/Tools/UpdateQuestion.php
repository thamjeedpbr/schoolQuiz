<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SaveQuestion;
use App\Http\Requests\Admin\UpdateQuestionRequest;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;

final class UpdateQuestion extends Tool
{
    public function __construct(private readonly SaveQuestion $save) {}

    public function name(): string
    {
        return 'update_question';
    }

    public function title(): string
    {
        return 'Edit a question';
    }

    public function description(): string
    {
        return 'Changes the fields you send on one question; the rest stay as they are. `options`, when sent, replace ALL options (send the full list). `question_group_id` moves it into that group only (null takes it out of every group). Status is changed with set_question_status, not here. Editing a verified question does not un-verify it - say so to the user if the answer key changed.';
    }

    public function inputSchema(): array
    {
        return self::schema(['id' => ['type' => 'integer', 'description' => 'Question id.'], ...QuestionFields::properties()], ['id']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $question = $this->question($args);
        $context->authorize('update', $question);

        $input = QuestionFields::toFormInput($args);
        unset($input['id']);

        if ($input === []) {
            throw new ToolError('Send at least one field to change.');
        }

        // The form request fills in options/payload as null when absent (the
        // panel always posts them); a partial edit must not wipe them.
        $data = array_intersect_key(
            $this->validateWith(UpdateQuestionRequest::class, $input, $context, $question),
            $input,
        );
        $question = $this->save->update($question, $data);

        // Same as the panel form: choosing a set means "this set only".
        if (array_key_exists('question_group_id', $input)) {
            $groupId = $data['question_group_id'] ?? null;
            $question->groups()->sync($groupId === null ? [] : [(int) $groupId]);
        }

        $context->summary = "question #{$question->id}";

        return QuestionPresenter::full($question->load(QuestionPresenter::RELATIONS));
    }
}
