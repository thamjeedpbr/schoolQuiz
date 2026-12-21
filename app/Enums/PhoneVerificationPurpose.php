<?php

declare(strict_types=1);

namespace App\Enums;

/** What a verified phone number is being used to do. A verification is good for one purpose only. */
enum PhoneVerificationPurpose: string
{
    case Register = 'register';
    case Login = 'login';
    case Reset = 'reset';
}
