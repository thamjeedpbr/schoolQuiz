<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\QuestionType;
use App\Models\Question;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Checks a submitted answer has the right shape for its question type, before the
 * grader runs. A malformed answer is a 422, not a silently wrong answer.
 */
final class ValidAnswerFormat implements ValidationRule
{
    public function __construct(private readonly ?Question $question) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->question === null || ! is_array($value)) {
            return;   // the question_id rule reports a missing question
        }

        match ($this->question->type) {
            QuestionType::Mcq,
            QuestionType::TrueFalse,
            QuestionType::ImageIdentify => $this->validateOptions($value, $fail),

            QuestionType::Match => $this->validateMatch($value, $fail),
            QuestionType::FillBlank => $this->validateBlanks($value, $fail),
        };
    }

    /** @param array<string, mixed> $value */
    private function validateOptions(array $value, Closure $fail): void
    {
        $single = $value['option_id'] ?? null;
        $many = $value['option_ids'] ?? null;

        if ($single !== null && is_numeric($single)) {
            return;
        }

        if (is_array($many) && $many !== [] && array_filter($many, 'is_numeric') === $many) {
            return;
        }

        $fail('Choose an option to answer this question.');
    }

    /** @param array<string, mixed> $value */
    private function validateMatch(array $value, Closure $fail): void
    {
        $pairs = $value['pairs'] ?? null;
        $expected = count($this->question->payload['pairs'] ?? []);

        if (! is_array($pairs) || count($pairs) !== $expected) {
            $fail("Match all {$expected} pairs before submitting.");

            return;
        }

        foreach ($pairs as $left => $right) {
            if (! is_numeric($left) || ! is_numeric($right)) {
                $fail('The match answer must map each left item to a right item.');

                return;
            }
        }
    }

    /** @param array<string, mixed> $value */
    private function validateBlanks(array $value, Closure $fail): void
    {
        $blanks = $value['blanks'] ?? null;

        if (! is_array($blanks) || $blanks === []) {
            $fail('Fill in the blank before submitting.');

            return;
        }

        foreach ($blanks as $answer) {
            if (! is_string($answer)) {
                $fail('Each blank must be answered with text.');

                return;
            }
        }
    }
}
