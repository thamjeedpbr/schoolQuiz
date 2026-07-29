<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an account stands.
 *
 * `cancelled` is not the same as `expired`: cancelling turns auto-renew off and
 * the family keeps everything until the date they paid for. Only `expired` means
 * the window has actually closed.
 */
enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Trialing => 'Free trial',
            self::Active => 'Active',
            self::PastDue => 'Payment overdue',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
        };
    }

    /**
     * Whether this status still buys full access.
     *
     * Note that the status alone is not the answer - `Subscription::isEntitled()`
     * also checks the date, because a row can say `active` after its window has
     * closed and before the nightly sweep has run.
     */
    public function grantsAccess(): bool
    {
        return match ($this) {
            self::Trialing, self::Active, self::Cancelled => true,
            self::PastDue, self::Expired => false,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
