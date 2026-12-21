<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/** Same checks as the panel's "Link translation" form. */
final class LinkTranslation extends Tool
{
    public function name(): string
    {
        return 'link_translation';
    }

    public function title(): string
    {
        return 'Link two questions as translations';
    }

    public function description(): string
    {
        return 'Marks a Malayalam and an English question as the same question, so a student who answers one is never served the other. Both must have a medium, and different ones. `unlink: true` removes question_id from its translation group instead.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'question_id' => ['type' => 'integer'],
            'translation_id' => ['type' => 'integer', 'description' => 'The same question in the other medium.'],
            'unlink' => ['type' => 'boolean'],
        ], ['question_id']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $question = $this->question($args, 'question_id');
        $context->authorize('update', $question);

        if ((bool) ($args['unlink'] ?? false)) {
            $question->forceFill(['translation_group_id' => null])->save();
            $context->summary = "unlinked #{$question->id}";

            return ['unlinked' => $question->id];
        }

        $twin = $this->question($args, 'translation_id');

        if ($twin->is($question)) {
            throw new ToolError('A question cannot be its own translation.');
        }

        if ($question->medium === null || $twin->medium === null) {
            throw new ToolError('A question set to "any medium" is already served in both languages, so it cannot have a translation.');
        }

        if ($twin->medium === $question->medium) {
            throw new ToolError('Linked questions must be in different mediums.');
        }

        $question->linkTranslation($twin);
        $context->summary = "linked #{$question->id} with #{$twin->id}";

        return ['linked' => [$question->id, $twin->id], 'translation_group_id' => $question->translation_group_id];
    }
}
