<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/** What a help desk report is about. */
enum SupportCategory: string
{
    use HasEnumHelpers;

    /** Wrong answer key, typo, bad picture - something an editor must fix. */
    case QuestionError = 'question_error';
    /** The student does not understand a question or its answer. */
    case Doubt = 'doubt';
    /** The app misbehaved. */
    case Technical = 'technical';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::QuestionError => 'Mistake in a question',
            self::Doubt => 'Doubt',
            self::Technical => 'Technical problem',
            self::Other => 'Other',
        };
    }
}
