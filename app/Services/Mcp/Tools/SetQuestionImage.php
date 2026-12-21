<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Services\Mcp\ImageAttacher;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/** The question form's picture, for image-identification questions. */
final class SetQuestionImage extends Tool
{
    public function __construct(private readonly ImageAttacher $attach) {}

    public function name(): string
    {
        return 'set_question_image';
    }

    public function title(): string
    {
        return 'Set or remove a question\'s picture';
    }

    public function description(): string
    {
        return 'Sets the picture shown with a question (image_identify questions need one), replacing any existing picture, or removes it with `remove: true`. ChatGPT: pass the attached image in `image`. Otherwise give an https link in `image_url`, or use get_upload_link so the user uploads it.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'id' => ['type' => 'integer', 'description' => 'Question id.'],
            'image' => self::chatFile('ChatGPT: the image the user attached. JPEG, PNG or WebP, up to 4 MB.'),
            'image_url' => ['type' => 'string', 'description' => 'https link to the image.'],
            'remove' => ['type' => 'boolean'],
        ], ['id']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function fileParams(): array
    {
        return ['image'];
    }

    public function handle(array $args, McpContext $context): array
    {
        $question = $this->question($args);
        $context->authorize('update', $question);

        if ((bool) ($args['remove'] ?? false)) {
            $question->clearMediaCollection(Question::IMAGE);
            $question->touch();
            $context->summary = "question #{$question->id} picture removed";

            return ['question_id' => $question->id, 'image_url' => null];
        }

        $images = $this->images($args, 'image', 'image_url');

        if (count($images) !== 1) {
            throw new ToolError('Send exactly one picture: `image` (attached in ChatGPT) or `image_url`.');
        }

        $this->attach->questionImage($question, $images[0]);
        $context->summary = "question #{$question->id} picture set";

        return ['question_id' => $question->id, 'image_url' => $question->fresh()?->imageUrl(), 'edit_url' => route('admin.questions.edit', $question)];
    }
}
