<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Services\Mcp\McpContext;

/**
 * The verified tick: a PERSON read the wording and checked the answer key.
 * The instructions tell the assistant never to tick it on its own judgement.
 */
final class VerifyQuestions extends Tool
{
    public function name(): string
    {
        return 'verify_questions';
    }

    public function title(): string
    {
        return 'Mark questions verified';
    }

    public function description(): string
    {
        return 'Ticks (verified: true) or unticks (false) "verified" - it means the signed-in person has checked the wording and the answer key. Only do this when the user says they checked these questions; never on your own judgement. Re-ticking keeps who verified it first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'ids' => self::idList('Question ids.'),
            'verified' => ['type' => 'boolean'],
        ], ['ids', 'verified']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $verifying = (bool) ($args['verified'] ?? true);
        $ids = $this->ids($args);
        $questions = Question::query()->whereIn('id', $ids)->get();
        $updated = [];

        foreach ($questions as $question) {
            if ($context->user->cannot('verify', $question)) {
                continue;
            }

            if ($verifying !== $question->isVerified()) {
                $question->forceFill([
                    'verified_at' => $verifying ? now() : null,
                    'verified_by' => $verifying ? $context->user->id : null,
                ])->save();
            }

            $updated[] = $question->id;
        }

        $context->summary = ($verifying ? 'verified' : 'unverified').': #'.implode(', #', $updated ?: [0]);

        return [
            'verified' => $verifying,
            'updated' => $updated,
            'refused' => array_values(array_diff($questions->pluck('id')->all(), $updated)),
            'not_found' => array_values(array_diff($ids, $questions->pluck('id')->all())),
        ];
    }
}
