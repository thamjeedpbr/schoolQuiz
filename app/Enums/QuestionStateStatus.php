<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * A student's relationship with one question.
 *
 *   served  - handed to the client, not yet answered (blocks duplicate serving)
 *   correct - retired; never served to this student again
 *   wrong   - due to return once next_review_at passes
 */
enum QuestionStateStatus: string
{
    use HasEnumHelpers;

    case Served = 'served';
    case Correct = 'correct';
    case Wrong = 'wrong';

    public function isRetired(): bool
    {
        return $this === self::Correct;
    }
}
