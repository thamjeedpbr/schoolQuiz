<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

enum RewardType: string
{
    use HasEnumHelpers;

    case DailyLogin = 'daily_login';
    case Weekly = 'weekly';
    case Milestone = 'milestone';
}
