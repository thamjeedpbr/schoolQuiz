<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

enum QuestionType: string
{
    use HasEnumHelpers;

    case Mcq = 'mcq';
    case TrueFalse = 'true_false';
    case ImageIdentify = 'image_identify';
    case Match = 'match';
    case FillBlank = 'fill_blank';

    /** Types whose answers live in question_options. */
    public function usesOptions(): bool
    {
        return match ($this) {
            self::Mcq, self::TrueFalse, self::ImageIdentify => true,
            self::Match, self::FillBlank => false,
        };
    }

    /** Types whose answer data lives in questions.payload. */
    public function usesPayload(): bool
    {
        return ! $this->usesOptions();
    }

    public function label(): string
    {
        return match ($this) {
            self::Mcq => 'Multiple Choice',
            self::TrueFalse => 'True / False',
            self::ImageIdentify => 'Image Identification',
            self::Match => 'Match the Following',
            self::FillBlank => 'Fill in the Blanks',
        };
    }
}
