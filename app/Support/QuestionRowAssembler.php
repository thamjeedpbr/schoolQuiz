<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Turns raw option / blank / pair values into the exact array shapes
 * SaveQuestion expects - shared by the Excel importer and the AI generator, so
 * a question can never enter the bank in two different shapes depending on
 * which door it came through.
 *
 * Callers hand in already-extracted values (a list of option texts, the
 * correct indexes); pulling those out of a spreadsheet row or a model's JSON
 * reply stays with the caller, because that part genuinely differs.
 *
 * Every failure is a RuntimeException with a message fit for the row-level
 * error lists both screens show.
 */
final class QuestionRowAssembler
{
    /**
     * @param  list<string|null>  $bodies  option texts in order; nulls/blanks are skipped
     * @param  list<int>  $correct  1-based positions in $bodies that are right
     * @return list<array{body: string, is_correct: bool, order: int}>
     */
    public static function options(array $bodies, array $correct): array
    {
        if ($correct === []) {
            throw new \RuntimeException('No correct option marked - put the option number in "correct".');
        }

        $options = [];

        foreach ($bodies as $index => $raw) {
            $body = Sanitizer::text($raw);

            if ($body === null) {
                continue;
            }

            $options[] = [
                'body' => $body,
                'is_correct' => in_array($index + 1, $correct, true),
                'order' => count($options),
            ];
        }

        if (count($options) < 2) {
            throw new \RuntimeException('A question needs at least two options.');
        }

        if (! collect($options)->contains('is_correct', true)) {
            throw new \RuntimeException('The "correct" column does not match any filled-in option.');
        }

        return $options;
    }

    /**
     * @param  list<string|null>  $accepted  every answer that should be graded correct
     * @return array{blanks: list<array{position: int, accepted: list<string>, case_sensitive: bool}>}
     */
    public static function blanks(array $accepted): array
    {
        $answers = collect($accepted)
            ->map(static fn (?string $v): string => trim((string) $v))
            ->filter()
            ->values()
            ->all();

        if ($answers === []) {
            throw new \RuntimeException('Fill-in-the-blank needs accepted answers in the "blanks" column.');
        }

        return ['blanks' => [['position' => 1, 'accepted' => $answers, 'case_sensitive' => false]]];
    }

    /**
     * @param  list<array{left: string|null, right: string|null}>  $rawPairs
     * @return array{pairs: list<array{left: string, right: string}>}
     */
    public static function pairs(array $rawPairs): array
    {
        $pairs = [];

        foreach ($rawPairs as $pair) {
            $left = trim((string) ($pair['left'] ?? ''));
            $right = trim((string) ($pair['right'] ?? ''));

            if ($left !== '' && $right !== '') {
                $pairs[] = ['left' => $left, 'right' => $right];
            }
        }

        if (count($pairs) < 2) {
            throw new \RuntimeException('A match question needs at least two "left | right" pairs.');
        }

        return ['pairs' => $pairs];
    }
}
