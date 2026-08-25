<?php

declare(strict_types=1);

namespace App\Support\Payments;

/**
 * An order the gateway has accepted, reduced to the three things we need: its
 * id, what it is for, and in what currency.
 */
final readonly class GatewayOrder
{
    public function __construct(
        public string $id,
        public int $amount,
        public string $currency,
    ) {}
}
