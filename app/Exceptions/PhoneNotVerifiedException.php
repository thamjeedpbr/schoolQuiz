<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A phone verification that cannot be spent: unknown, unproven, already used,
 * for another number or purpose, or too old. One message for all of them, so the
 * endpoint does not become a way to probe references.
 */
final class PhoneNotVerifiedException extends DomainException
{
    public function __construct()
    {
        parent::__construct('That phone number has not been verified. Please verify it again.');
    }

    public function errorCode(): string
    {
        return 'PHONE_NOT_VERIFIED';
    }

    public function status(): int
    {
        return 422;
    }
}
