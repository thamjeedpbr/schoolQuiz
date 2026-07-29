<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Resolves which language translatable content should be rendered in.
 *
 * Order: the student's medium_preference -> Accept-Language -> fallback.
 *
 * The profile setting deliberately outranks the header: medium_preference is an
 * explicit in-app choice, while Accept-Language is usually just the device default
 * (HTTP clients send "en-US" whether or not anyone chose English). A Malayalam
 * student on an English-locale phone must still get Malayalam.
 *
 * This is the only place that order is defined.
 */
final class Locale
{
    /** @return list<string> */
    public static function supported(): array
    {
        return config('quiz.locales');
    }

    public static function fallback(): string
    {
        return config('quiz.fallback_locale');
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && in_array($locale, self::supported(), true);
    }

    /**
     * The locale for the current request.
     */
    public static function current(): string
    {
        // getAttribute() rather than ->medium_preference so this stays honest for
        // guests and for any authenticatable that does not carry the column.
        $preference = Auth::user()?->getAttribute('medium_preference');
        $preference = is_object($preference) ? $preference->value : $preference;

        if (self::isSupported($preference)) {
            return (string) $preference;
        }

        $header = request()->header('Accept-Language');

        if ($header !== null) {
            // "ml-IN,ml;q=0.9,en;q=0.8" -> "ml"
            $primary = strtolower(substr(trim(explode(',', $header)[0]), 0, 2));

            if (self::isSupported($primary)) {
                return $primary;
            }
        }

        return self::fallback();
    }

    /**
     * Pick the best available value out of a translatable array.
     *
     * @param  array<string, string|null>  $values
     */
    public static function pick(array $values, ?string $locale = null): ?string
    {
        $locale ??= self::current();

        foreach ([$locale, self::fallback(), ...self::supported()] as $candidate) {
            $value = $values[$candidate] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
