<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

enum UserStatus: string
{
    use HasEnumHelpers;

    case Active = 'active';
    case Suspended = 'suspended';
    case Deleted = 'deleted';

    public function canLogIn(): bool
    {
        return $this === self::Active;
    }
}
