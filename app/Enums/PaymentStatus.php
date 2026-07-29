<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The life of one payment attempt. `created` is a row we made before sending the
 * family to the gateway - a failed payment is a record, not a gap.
 */
enum PaymentStatus: string
{
    case Created = 'created';
    case Paid = 'paid';
    case Failed = 'failed';
    case Refunded = 'refunded';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
