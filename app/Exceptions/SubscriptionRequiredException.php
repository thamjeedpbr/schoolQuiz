<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A lapsed account has used its small daily allowance.
 *
 * Deliberately not a lock: they answered today, they simply cannot answer more
 * until tomorrow or until they subscribe. The message says which, and the
 * context says how many they had, so the app can be specific rather than vague.
 */
final class SubscriptionRequiredException extends DomainException
{
    public function __construct(private readonly int $limit)
    {
        parent::__construct(
            $limit > 0
                ? "You have used today's {$limit} free questions. Subscribe to keep going."
                : 'Without a plan, the daily quiz is free once a day. Subscribe to keep practising.',
        );
    }

    public function errorCode(): string
    {
        return 'SUBSCRIPTION_REQUIRED';
    }

    public function status(): int
    {
        return 402;   // Payment Required - the one status code that fits exactly.
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return ['daily_limit' => $this->limit];
    }
}
