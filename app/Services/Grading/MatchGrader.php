<?php

declare(strict_types=1);

namespace App\Services\Grading;

use App\Models\Question;

/**
 * Match the following. The pairs live in questions.payload as an ordered list, so
 * the correct answer is simply "left i goes with right i" - the app shuffles the
 * right column for display and sends back the mapping it built.
 */
final class MatchGrader implements Grader
{
    /** @param array<string, mixed> $answer */
    public function grade(Question $question, array $answer): GradeResult
    {
        $pairs = $question->payload['pairs'] ?? [];
        $submitted = $this->normalise($answer['pairs'] ?? []);

        $expected = [];
        foreach (array_keys($pairs) as $index) {
            $expected[(int) $index] = (int) $index;
        }

        ksort($submitted);
        ksort($expected);

        return new GradeResult(
            isCorrect: $submitted === $expected,
            normalisedAnswer: ['pairs' => $submitted],
        );
    }

    /** @return array<string, mixed> */
    public function correctAnswer(Question $question): array
    {
        $pairs = $question->payload['pairs'] ?? [];

        $mapping = [];
        foreach (array_keys($pairs) as $index) {
            $mapping[(int) $index] = (int) $index;
        }

        return ['pairs' => $mapping, 'detail' => $pairs];
    }

    /**
     * @param  mixed  $pairs
     * @return array<int, int>
     */
    private function normalise(mixed $pairs): array
    {
        if (! is_array($pairs)) {
            return [];
        }

        $clean = [];
        foreach ($pairs as $left => $right) {
            if (is_numeric($left) && is_numeric($right)) {
                $clean[(int) $left] = (int) $right;
            }
        }

        return $clean;
    }
}
