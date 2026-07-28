<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The question was never served to this student, or the serve grace window has
 * elapsed and it has returned to the pool. The client should re-fetch the feed.
 */
final class ServeExpiredException extends DomainException
{
    public function __construct(string $message = 'This question is no longer active. Please load the next questions.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'SERVE_EXPIRED';
    }

    public function status(): int
    {
        return 409;
    }
}
