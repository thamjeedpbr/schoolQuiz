<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\GroupPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

final class GetQuestionGroup extends Tool
{
    public function name(): string
    {
        return 'get_question_group';
    }

    public function title(): string
    {
        return 'Get a question group';
    }

    public function description(): string
    {
        return 'One question group in full: type, medium, passage or video, class, subject, whether it is live, photos (with ids) and icon, its questions in order, who made it and when it was created and last changed. Group ids come from list_lookups.';
    }

    public function inputSchema(): array
    {
        return self::schema(['id' => ['type' => 'integer']], ['id']);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('viewAny', Question::class);

        $group = QuestionGroup::query()->with(GroupPresenter::RELATIONS)->find((int) ($args['id'] ?? 0))
            ?? throw new ToolError('That question group does not exist.');

        return GroupPresenter::full($group);
    }
}
