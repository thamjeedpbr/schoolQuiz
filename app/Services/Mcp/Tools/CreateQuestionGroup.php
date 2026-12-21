<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Services\Mcp\GroupPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

final class CreateQuestionGroup extends SaveGroupTool
{
    public function name(): string
    {
        return 'create_question_group';
    }

    public function title(): string
    {
        return 'Create a question group';
    }

    public function description(): string
    {
        return 'Creates a question group (a themed quiz, a read-and-answer passage with photos, or a watch-and-answer video) and optionally adds existing questions to it (`question_ids`, in order). It starts INACTIVE unless is_active is true; students see it only when active and inside its dates. Photos: ChatGPT can pass attached images in `photos`/`icon`; otherwise give https links in `photo_urls`/`icon_url`, or create it first and use get_upload_link so the user uploads them. Confirm the details with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            ...GroupFields::properties(),
            'question_ids' => self::idList('Existing questions to put in the group, in order.'),
            ...GroupFields::pictureProperties(),
        ], ['type', 'medium', 'name']);
    }

    public function handle(array $args, McpContext $context): array
    {
        $input = ['order' => 0, 'is_active' => false, 'is_featured' => false, ...$this->fields($args)];

        // Checked before anything is saved, so a wrong-medium question does not
        // leave a half-made group (and its uploaded photos) behind.
        $ids = is_array($args['question_ids'] ?? null) ? array_map('intval', $args['question_ids']) : [];
        $wrong = Question::query()->whereIn('id', $ids)->whereNotNull('medium')
            ->where('medium', '!=', (string) ($input['medium'] ?? ''))->pluck('id')->all();

        if ($wrong !== []) {
            throw new ToolError('These questions are not in the group\'s medium: #'.implode(', #', $wrong).'.');
        }

        $group = $this->persist($input, $args, $context, null);

        if (($args['question_ids'] ?? []) !== []) {
            (new AddQuestionsToGroup)->handle(['group_id' => $group->id, 'ids' => $args['question_ids']], $context);
            $group->load('questions.grade', 'questions.subject');
        }

        $context->summary = "group #{$group->id} created";

        return GroupPresenter::full($group);
    }
}
