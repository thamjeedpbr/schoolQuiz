<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The student hit the daily scored-answer cap. Answers still record and still
 * update mastery - they simply stop earning ranking points for the rest of the day.
 */
final class DailyLimitReachedException extends DomainException
{
    public function __construct(string $message = "You've reached today's scoring limit. Keep practising - answers still count towards your progress.")
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'DAILY_LIMIT_REACHED';
    }

    public function status(): int
    {
        return 429;
    }
}
