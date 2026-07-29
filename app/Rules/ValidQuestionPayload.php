<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\QuestionType;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates questions.payload for the two types whose answers do not live in
 * question_options. Used by store, update and bulk import, so a question can never
 * reach the bank in a shape the grader cannot read.
 */
final class ValidQuestionPayload implements ValidationRule
{
    public function __construct(private readonly ?QuestionType $type) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->type === null || $this->type->usesOptions()) {
            return;   // answers live in question_options; payload is optional extras
        }

        if (! is_array($value)) {
            $fail("The :attribute must describe the answers for a {$this->type->label()} question.");

            return;
        }

        match ($this->type) {
            QuestionType::Match => $this->validateMatch($value, $fail),
            QuestionType::FillBlank => $this->validateBlanks($value, $fail),
            default => null,
        };
    }

    /** @param array<mixed> $value */
    private function validateMatch(array $value, Closure $fail): void
    {
        $pairs = $value['pairs'] ?? null;

        if (! is_array($pairs) || count($pairs) < 2) {
            $fail('A match question needs at least two pairs.');

            return;
        }

        foreach ($pairs as $index => $pair) {
            $left = is_array($pair) ? ($pair['left'] ?? null) : null;
            $right = is_array($pair) ? ($pair['right'] ?? null) : null;

            if (! is_string($left) || trim($left) === '' || ! is_string($right) || trim($right) === '') {
                $fail("Pair ".($index + 1)." needs both a left and a right side.");

                return;
            }
        }
    }

    /** @param array<mixed> $value */
    private function validateBlanks(array $value, Closure $fail): void
    {
        $blanks = $value['blanks'] ?? null;

        if (! is_array($blanks) || $blanks === []) {
            $fail('A fill-in-the-blank question needs at least one blank.');

            return;
        }

        foreach ($blanks as $index => $blank) {
            $accepted = is_array($blank) ? ($blank['accepted'] ?? null) : null;

            if (! is_array($accepted) || $accepted === []) {
                $fail('Blank '.($index + 1).' needs at least one accepted answer.');

                return;
            }

            foreach ($accepted as $answer) {
                if (! is_string($answer) || trim($answer) === '') {
                    $fail('Blank '.($index + 1).' has an empty accepted answer.');

                    return;
                }
            }
        }
    }
}
