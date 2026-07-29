<?php

declare(strict_types=1);

namespace App\Services\Grading;

use App\Models\Question;

/**
 * Grades every type whose answers live in question_options - MCQ, true/false and
 * image identification. They differ only in how the app renders them, so one
 * grader serves all three.
 *
 * The answer is correct when the chosen option ids match the correct ones exactly,
 * which makes multiple-correct questions work without a separate code path.
 */
final class OptionGrader implements Grader
{
    /** @param array<string, mixed> $answer */
    public function grade(Question $question, array $answer): GradeResult
    {
        $chosen = $this->chosenIds($answer);

        $correct = $question->options
            ->where('is_correct', true)
            ->pluck('id')
            ->map(static fn (int $id): int => $id)
            ->sort()
            ->values()
            ->all();

        // Ignore ids that do not belong to this question rather than trusting them.
        $valid = $question->options->pluck('id')->all();
        $chosen = array_values(array_intersect($chosen, $valid));
        sort($chosen);

        return new GradeResult(
            isCorrect: $chosen !== [] && $chosen === $correct,
            normalisedAnswer: ['option_ids' => $chosen],
        );
    }

    /** @return array<string, mixed> */
    public function correctAnswer(Question $question): array
    {
        return [
            'option_ids' => $question->options->where('is_correct', true)->pluck('id')->values()->all(),
        ];
    }

    /**
     * Accepts either a single option_id or an option_ids array, so a plain MCQ
     * client and a multiple-correct client can use the same endpoint.
     *
     * @param  array<string, mixed>  $answer
     * @return list<int>
     */
    private function chosenIds(array $answer): array
    {
        if (isset($answer['option_id'])) {
            return [(int) $answer['option_id']];
        }

        $ids = $answer['option_ids'] ?? [];

        return is_array($ids)
            ? array_values(array_unique(array_map('intval', $ids)))
            : [];
    }
}
