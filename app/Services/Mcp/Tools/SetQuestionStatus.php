<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\ContentStatus;
use App\Models\Question;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/**
 * Publish, unpublish or archive - the panel's status buttons, with the same
 * per-question policy checks and the same approved_by stamp.
 */
final class SetQuestionStatus extends Tool
{
    private const STATUSES = ['active', 'inactive', 'archived'];

    public function name(): string
    {
        return 'set_question_status';
    }

    public function title(): string
    {
        return 'Publish, unpublish or archive questions';
    }

    public function description(): string
    {
        return 'status "active" publishes (students are served a question only when it is published AND verified), "inactive" takes it off the feed, "archived" retires it for good (answers already given keep pointing at it). Publishing and archiving are admin-only; questions the user may not change are listed in `refused`. Confirm with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'ids' => self::idList('Question ids.'),
            'status' => ['type' => 'string', 'enum' => self::STATUSES],
        ], ['ids', 'status']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $status = ContentStatus::tryFrom((string) ($args['status'] ?? ''));

        if ($status === null || ! in_array($status->value, self::STATUSES, true)) {
            throw new ToolError('`status` must be one of: '.implode(', ', self::STATUSES).'.');
        }

        $ids = $this->ids($args);
        $questions = Question::query()->whereIn('id', $ids)->get();
        $ability = $status === ContentStatus::Archived ? 'delete' : 'publish';
        $updated = [];
        $unverified = [];

        foreach ($questions as $question) {
            if ($context->user->cannot($ability, $question)) {
                continue;
            }

            match ($status) {
                ContentStatus::Active => $question->forceFill([
                    'status' => ContentStatus::Active,
                    'approved_by' => $context->user->id,
                    'approved_at' => now(),
                ])->save(),
                ContentStatus::Inactive => $question->deactivate(),
                default => $question->archive(),
            };

            $updated[] = $question->id;

            if ($status === ContentStatus::Active && ! $question->isVerified()) {
                $unverified[] = $question->id;
            }
        }

        $context->summary = "{$status->value}: #".implode(', #', $updated ?: [0]);

        return array_filter([
            'status' => $status->value,
            'updated' => $updated,
            'refused' => array_values(array_diff($questions->pluck('id')->all(), $updated)),
            'not_found' => array_values(array_diff($ids, $questions->pluck('id')->all())),
            'published_but_unverified' => $unverified === [] ? null : $unverified,
            'note' => $unverified === [] ? null : 'These are published but NOT verified, so students are still not served them until someone verifies them.',
        ], fn (mixed $v): bool => $v !== null);
    }
}
