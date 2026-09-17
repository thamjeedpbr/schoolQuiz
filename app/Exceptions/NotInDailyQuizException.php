<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The question is not part of today's daily quiz for this student.
 */
final class NotInDailyQuizException extends DomainException
{
    public function __construct(string $message = "That question is not in today's daily quiz.")
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'NOT_IN_DAILY_QUIZ';
    }

    public function status(): int
    {
        return 422;
    }
}
