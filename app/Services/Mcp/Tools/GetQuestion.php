<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;

final class GetQuestion extends Tool
{
    public function name(): string
    {
        return 'get_question';
    }

    public function title(): string
    {
        return 'Get a question';
    }

    public function description(): string
    {
        return 'One question in full: text, options with the correct answer marked, match/fill-blank payload, explanation, class, subject, topic, status, verification, groups and its translation link.';
    }

    public function inputSchema(): array
    {
        return self::schema(['id' => ['type' => 'integer', 'description' => 'Question id.']], ['id']);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('viewAny', Question::class);

        $question = $this->question($args)->load(QuestionPresenter::RELATIONS);

        $twins = $question->translation_group_id === null ? [] : Question::query()
            ->where('translation_group_id', $question->translation_group_id)
            ->whereKeyNot($question->id)
            ->get(['id', 'medium', 'body', 'created_at', 'updated_at'])
            ->map(fn (Question $q): array => ['id' => $q->id, 'medium' => $q->medium?->value, 'body' => $q->body, ...QuestionPresenter::stamps($q)])
            ->all();

        return QuestionPresenter::full($question) + ['translations' => $twins];
    }
}
