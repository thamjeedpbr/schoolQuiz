<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The question was already answered correctly and retired for this student, so it
 * cannot be answered again.
 */
final class QuestionAlreadyAnsweredException extends DomainException
{
    public function __construct(string $message = 'This question has already been answered.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'QUESTION_ALREADY_ANSWERED';
    }

    public function status(): int
    {
        return 409;
    }
}
