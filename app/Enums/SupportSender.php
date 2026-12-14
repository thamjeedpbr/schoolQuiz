<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/** Which side of a help desk conversation wrote a message. */
enum SupportSender: string
{
    use HasEnumHelpers;

    case Student = 'student';
    case Admin = 'admin';
}
