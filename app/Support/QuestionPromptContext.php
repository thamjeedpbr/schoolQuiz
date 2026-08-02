<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Medium;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Subject;
use App\Models\Topic;

/**
 * How this app describes a good question to a language model.
 *
 * Shared by both AI doors - the API generator (Services\Ai\QuestionGenerator)
 * and the copy-and-paste prompt builder (Services\Import\ImportPromptBuilder) -
 * so the two cannot drift into asking for different things. Only the output
 * format differs between them: one wants JSON back, the other a spreadsheet.
 *
 * The framing is built from data - the actual class, subject and exam category
 * rows - so renaming a subject in the panel changes what the model is told.
 */
final class QuestionPromptContext
{
    /**
     * @param  list<string>  $mediums  Medium values the questions must be written in
     * @return list<string> one sentence per line
     */
    public static function lines(
        Subject $subject,
        string $difficulty,
        array $mediums,
        ?Grade $grade = null,
        ?Topic $topic = null,
        ?ExamCategory $examCategory = null,
    ): array {
        $languages = collect($mediums)
            ->map(static fn (string $m): string => Medium::from($m)->label())
            ->implode(' and ');

        return array_values(array_filter([
            'You write practice questions for Kerala school students preparing for the '
                .'LSS and USS scholarship exams (objective type, no negative marking).',

            // Null is a deliberate answer here, not a missing one: a question
            // with no class is served to every child.
            'Target: '.($grade === null
                ? 'any class from 1 to 10 - general knowledge or reasoning that suits every child'
                : "Class {$grade->number}").'.',

            'Subject: '.$subject->translate('name', 'en').'.',
            $topic !== null ? 'Topic: '.$topic->translate('name', 'en').'.' : null,
            $examCategory !== null ? "Exam pattern: {$examCategory->code}." : null,
            "Difficulty: {$difficulty}.",

            "Language: {$languages}. Malayalam must be natural Kerala school Malayalam, "
                .'not a machine translation.',

            'Every question must be age-appropriate, factually correct, unambiguous, and '
                .'have exactly one defensible answer.',
        ]));
    }
}
