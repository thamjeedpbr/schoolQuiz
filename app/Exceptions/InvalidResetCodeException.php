<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * One exception for every way a reset can fail - wrong code, expired code, too
 * many guesses, no request outstanding.
 *
 * They are deliberately indistinguishable to the client: telling an attacker
 * "expired" rather than "no such request" confirms that the address is registered.
 */
final class InvalidResetCodeException extends DomainException
{
    public function __construct()
    {
        parent::__construct('That reset code is not valid. Please request a new one.');
    }

    public function errorCode(): string
    {
        return 'INVALID_RESET_CODE';
    }

    public function status(): int
    {
        return 422;
    }
}
