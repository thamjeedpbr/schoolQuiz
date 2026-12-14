<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A student wrote on a ticket an administrator has closed. A resolved ticket
 * reopens when written on; a closed one does not - the student opens a new one.
 */
final class SupportTicketClosedException extends DomainException
{
    public function __construct(string $message = 'This conversation is closed. Please start a new one.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'SUPPORT_TICKET_CLOSED';
    }

    public function status(): int
    {
        return 409;
    }
}
