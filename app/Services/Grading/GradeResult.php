<?php

declare(strict_types=1);

namespace App\Services\Grading;

/**
 * The outcome of grading one answer.
 *
 * `normalisedAnswer` is what gets stored in question_responses.answer - the
 * student's submission cleaned into a consistent shape, so reports can read it
 * years later without knowing how the client formatted it.
 */
final readonly class GradeResult
{
    /**
     * @param  array<string, mixed>  $normalisedAnswer
     */
    public function __construct(
        public bool $isCorrect,
        public array $normalisedAnswer,
    ) {}
}
