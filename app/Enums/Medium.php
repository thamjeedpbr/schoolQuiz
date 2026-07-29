<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * The medium a student studies in, chosen at registration.
 *
 * This is what decides the language every question, option and explanation is
 * rendered in - see Support\Locale.
 */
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

    /**
     * The name written in the language itself, so the registration dropdown reads
     * correctly to a student who does not know the other language.
     */
    public function nativeLabel(): string
    {
        return match ($this) {
            self::Malayalam => 'മലയാളം',
            self::English => 'English',
        };
    }
}
