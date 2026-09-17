<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The student has already answered this question in today's daily quiz. Each one is answered once.
 */
final class DailyQuizAlreadyAnsweredException extends DomainException
{
    public function __construct(string $message = 'You have already answered this question today.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'DAILY_QUIZ_ALREADY_ANSWERED';
    }

    public function status(): int
    {
        return 409;
    }
}
