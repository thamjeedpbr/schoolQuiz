<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The request used an account-level token on an endpoint that acts for a student.
 *
 * The app should call POST /students/{student}/token to get a token bound to the
 * child it wants to work as.
 */
final class NoStudentSelectedException extends DomainException
{
    public function __construct(string $message = 'Choose which student this is for before continuing.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'NO_STUDENT_SELECTED';
    }

    public function status(): int
    {
        return 409;
    }
}
