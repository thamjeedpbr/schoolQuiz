<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * There is no daily quiz for this student today - no class set, or nothing in the bank to build one from.
 */
final class NoDailyQuizException extends DomainException
{
    public function __construct(string $message = 'There is no daily quiz for you today. Check back tomorrow.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'NO_DAILY_QUIZ';
    }

    public function status(): int
    {
        return 404;
    }
}
