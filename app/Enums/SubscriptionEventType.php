<?php

declare(strict_types=1);

namespace App\Enums;

/** What happened to a subscription, and why the history says what it says. */
enum SubscriptionEventType: string
{
    case TrialStarted = 'trial_started';
    case Granted = 'granted';
    case Extended = 'extended';
    case PlanChanged = 'plan_changed';
    case SlotsChanged = 'slots_changed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Renewed = 'renewed';

    public function label(): string
    {
        return match ($this) {
            self::TrialStarted => 'Trial started',
            self::Granted => 'Granted by an administrator',
            self::Extended => 'Extended',
            self::PlanChanged => 'Plan changed',
            self::SlotsChanged => 'Student slots changed',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
            self::Renewed => 'Renewed',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
