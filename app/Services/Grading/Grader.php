<?php

declare(strict_types=1);

namespace App\Services\Grading;

use App\Models\Question;

/**
 * Grades one question type. Adding a sixth type is a new class plus an enum case -
 * nothing else in the system changes.
 */
interface Grader
{
    /**
     * @param  array<string, mixed>  $answer  exactly what the student submitted
     */
    public function grade(Question $question, array $answer): GradeResult;

    /**
     * The correct answer, for the response returned AFTER the student has committed.
     *
     * @return array<string, mixed>
     */
    public function correctAnswer(Question $question): array;
}
