<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SaveQuestion;
use App\Http\Requests\Admin\UpdateQuestionRequest;
use App\Models\Question;
use App\Services\Mcp\ImageAttacher;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;

final class UpdateQuestion extends Tool
{
    public function __construct(
        private readonly SaveQuestion $save,
        private readonly ImageAttacher $attach,
    ) {}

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
        return 'Changes the fields you send on one question; the rest stay as they are. `options`, when sent, replace ALL options (send the full list). The picture: `image` (ChatGPT attachment) or `image_url` replaces the current one, which is deleted; `remove_image: true` takes it off. For a picture on the user\'s device use get_upload_link. `question_group_id` moves it into that group only (null takes it out of every group). Status is changed with set_question_status, not here. Editing a verified question does not un-verify it - say so to the user if the answer key changed.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'id' => ['type' => 'integer', 'description' => 'Question id.'],
            ...QuestionFields::properties(),
            'image' => self::chatFile('ChatGPT: the new picture the user attached. JPEG, PNG or WebP, up to 4 MB.'),
            'image_url' => ['type' => 'string', 'description' => 'https link to the new picture.'],
            'remove_image' => ['type' => 'boolean', 'description' => 'Take the current picture off.'],
        ], ['id']);
    }

    public function fileParams(): array
    {
        return ['image'];
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $question = $this->question($args);
        $context->authorize('update', $question);

        // Refused, not ignored: the assistant would otherwise report a change
        // that never happened. `status` has its own tool, and says so.
        $unknown = array_diff(array_keys($args), array_keys($this->inputSchema()['properties']), ['status']);

        if ($unknown !== []) {
            throw new ToolError('Unknown field(s): '.implode(', ', $unknown).'. Nothing was changed.');
        }

        $images = $this->images($args, 'image', 'image_url');
        $remove = (bool) ($args['remove_image'] ?? false);

        if (count($images) > 1 || ($images !== [] && $remove)) {
            throw new ToolError('Send one picture, or remove the current one - not both.');
        }

        $input = QuestionFields::toFormInput(array_diff_key($args, array_flip(['id', 'image', 'image_url', 'remove_image'])));

        if ($input === [] && $images === [] && ! $remove) {
            throw new ToolError('Send at least one field to change.');
        }

        // The form request fills in options/payload as null when absent (the
        // panel always posts them); a partial edit must not wipe them.
        $data = $input === [] ? [] : array_intersect_key(
            $this->validateWith(UpdateQuestionRequest::class, $input, $context, $question),
            $input,
        );

        // Checked before anything is saved, so a refused picture does not leave
        // half the edit behind.
        if ($images !== []) {
            $this->attach->checkQuestionImage($images[0]);
        }

        if ($data !== []) {
            $question = $this->save->update($question, $data);
        }

        if ($images !== []) {
            $this->attach->questionImage($question, $images[0]);
        } elseif ($remove) {
            $question->clearMediaCollection(Question::IMAGE);
            $question->touch();
        }

        // Same as the panel form: choosing a set means "this set only".
        if (array_key_exists('question_group_id', $input)) {
            $groupId = $data['question_group_id'] ?? null;
            $question->groups()->sync($groupId === null ? [] : [(int) $groupId]);
        }

        $context->summary = "question #{$question->id}"
            .match (true) {
                $images !== [] => ' (picture replaced)',
                $remove => ' (picture removed)',
                default => '',
            };

        return QuestionPresenter::full(($question->fresh() ?? $question)->load(QuestionPresenter::RELATIONS));
    }
}
