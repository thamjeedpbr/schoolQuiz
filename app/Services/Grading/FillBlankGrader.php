<?php

declare(strict_types=1);

namespace App\Services\Grading;

use App\Models\Question;
use App\Support\Sanitizer;

/**
 * Fill in the blanks. Each blank carries a list of accepted answers, so
 * "180" and "one hundred eighty" can both be right.
 *
 * Comparison is trimmed, whitespace-collapsed and Unicode NFC-normalised, because
 * two visually identical Malayalam strings can differ byte for byte - without that
 * a correct answer would be marked wrong.
 */
final class FillBlankGrader implements Grader
{
    /** @param array<string, mixed> $answer */
    public function grade(Question $question, array $answer): GradeResult
    {
        $blanks = $question->payload['blanks'] ?? [];
        $submitted = is_array($answer['blanks'] ?? null) ? $answer['blanks'] : [];

        $normalised = [];
        $allCorrect = $blanks !== [];

        foreach ($blanks as $blank) {
            $position = (int) ($blank['position'] ?? 0);
            $given = $submitted[$position] ?? $submitted[(string) $position] ?? null;
            $given = is_string($given) ? $given : '';

            $normalised[$position] = trim($given);

            if (! $this->matches($given, $blank)) {
                $allCorrect = false;
            }
        }

        return new GradeResult(
            isCorrect: $allCorrect,
            normalisedAnswer: ['blanks' => $normalised],
        );
    }

    /** @return array<string, mixed> */
    public function correctAnswer(Question $question): array
    {
        $blanks = [];

        foreach ($question->payload['blanks'] ?? [] as $blank) {
            // The first accepted answer is the canonical one to show the student.
            $blanks[(int) ($blank['position'] ?? 0)] = $blank['accepted'][0] ?? '';
        }

        return ['blanks' => $blanks];
    }

    /** @param array<string, mixed> $blank */
    private function matches(string $given, array $blank): bool
    {
        $caseSensitive = (bool) ($blank['case_sensitive'] ?? false);
        $given = $this->clean($given, $caseSensitive);

        if ($given === '') {
            return false;
        }

        foreach ($blank['accepted'] ?? [] as $accepted) {
            if (is_string($accepted) && $this->clean($accepted, $caseSensitive) === $given) {
                return true;
            }
        }

        return false;
    }

    private function clean(string $value, bool $caseSensitive): string
    {
        $value = Sanitizer::normalize(trim($value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return $caseSensitive ? $value : mb_strtolower($value);
    }
}
