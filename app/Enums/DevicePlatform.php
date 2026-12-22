<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/** What a family opened the app on: one of the two phone apps, or a browser. */
enum DevicePlatform: string
{
    use HasEnumHelpers;

    case Android = 'android';
    case Ios = 'ios';

    /** Any browser, a phone's included. */
    case Web = 'web';

    public function label(): string
    {
        return match ($this) {
            self::Android => 'Android app',
            self::Ios => 'iOS app',
            self::Web => 'Web browser',
        };
    }
}
