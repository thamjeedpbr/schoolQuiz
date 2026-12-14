<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Online payment is switched off on this server - no gateway credentials.
 *
 * A plain refusal rather than a 500: the family did nothing wrong, and the app
 * can tell them to try again later instead of showing a broken checkout.
 */
final class PaymentsUnavailableException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Online payment is not available right now. Please try again later.');
    }

    public function errorCode(): string
    {
        return 'PAYMENTS_UNAVAILABLE';
    }

    public function status(): int
    {
        return 503;
    }
}
