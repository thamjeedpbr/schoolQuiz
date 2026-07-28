<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A double-tapped claim button. The unique index on reward_claims already makes
 * claiming idempotent; this turns the collision into a clean client-facing code.
 */
final class RewardAlreadyClaimedException extends DomainException
{
    public function __construct(string $message = 'This reward has already been claimed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'REWARD_ALREADY_CLAIMED';
    }

    public function status(): int
    {
        return 409;
    }
}
