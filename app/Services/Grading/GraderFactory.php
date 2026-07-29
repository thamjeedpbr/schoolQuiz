<?php

declare(strict_types=1);

namespace App\Services\Grading;

use App\Enums\QuestionType;

/**
 * Picks the grader for a question type. The only place types map to grading logic,
 * so a new type is one class and one enum case.
 */
final class GraderFactory
{
    public function __construct(
        private readonly OptionGrader $optionGrader,
        private readonly MatchGrader $matchGrader,
        private readonly FillBlankGrader $fillBlankGrader,
    ) {}

    public function for(QuestionType $type): Grader
    {
        return match ($type) {
            // These three differ only in how the app renders them.
            QuestionType::Mcq,
            QuestionType::TrueFalse,
            QuestionType::ImageIdentify => $this->optionGrader,

            QuestionType::Match => $this->matchGrader,
            QuestionType::FillBlank => $this->fillBlankGrader,
        };
    }
}
