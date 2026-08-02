<?php

declare(strict_types=1);

namespace App\Support;


/**
 * Resolves which language INTERFACE LABELS are rendered in - subject names, level
 * titles, exam category names, badge names.
 *
 * Order: Accept-Language -> fallback. Nothing else.
 *
 * `medium_preference` is deliberately NOT consulted. The medium chooses which
 * QUESTIONS a child is served - a Malayalam-medium child gets Malayalam question
 * rows, an English-medium child gets English ones - and that is the whole of its
 * job. Letting it drive the interface too meant switching child re-labelled the
 * entire app around them: the subject list, the level title, the badge names.
 * The chrome should sit still while the content changes.
 *
 * Questions are unaffected by this class. They are single-medium rows selected by
 * `ServeQuestions` on `medium_preference`, never translated through here.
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
