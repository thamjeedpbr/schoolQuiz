<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\Feature;

/**
 * The account's plan does not include this.
 *
 * Different from SUBSCRIPTION_REQUIRED, which is a used-up daily allowance on
 * something the account may do. This is a door the plan never opened, and the
 * app answers it with the plans page. The feature code travels with it so the
 * app can say what was locked without parsing the message.
 */
final class FeatureLockedException extends DomainException
{
    public function __construct(private readonly Feature $feature)
    {
        parent::__construct("{$feature->label()} is part of a paid plan. Choose a plan to unlock it.");
    }

    public function errorCode(): string
    {
        return 'FEATURE_LOCKED';
    }

    public function status(): int
    {
        return 402;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return ['feature' => $this->feature->value];
    }
}
