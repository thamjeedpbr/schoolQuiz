<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/** A student's preferred content language. */
enum Medium: string
{
    use HasEnumHelpers;

    case Malayalam = 'ml';
    case English = 'en';

    public function label(): string
    {
        return match ($this) {
            self::Malayalam => 'Malayalam',
            self::English => 'English',
        };
    }
}
