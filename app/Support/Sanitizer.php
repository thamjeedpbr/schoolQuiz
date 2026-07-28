<?php

declare(strict_types=1);

namespace App\Support;

use Normalizer;

/**
 * Central input cleaning, applied by BaseFormRequest to every write request.
 *
 * Two things matter here beyond the obvious trimming: admins paste question text
 * straight out of Word and PDFs, so markup has to be stripped rather than trusted;
 * and Malayalam is normalised to NFC so that visually identical strings compare and
 * search as equal.
 */
final class Sanitizer
{
    /** Tags allowed to survive ::html() - deliberately minimal. */
    private const ALLOWED_HTML = '<b><strong><i><em><u><sup><sub><br>';

    /**
     * Plain text: no markup, collapsed whitespace, NFC-normalised.
     */
    public static function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = strip_tags($value);
        $value = self::normalize($value);
        $value = preg_replace('/[ \t]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s*\n\s*/u', "\n", $value) ?? $value;

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Rich text for the few fields that allow simple inline formatting.
     */
    public static function html(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = strip_tags($value, self::ALLOWED_HTML);
        $value = self::normalize($value);
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    public static function slug(?string $value): ?string
    {
        $value = self::text($value);

        return $value === null ? null : str($value)->slug()->value();
    }

    /** Digits only - what we store for phone numbers. */
    public static function phone(?string $value): ?string
    {
        return self::digits($value);
    }

    public static function digits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/\D+/', '', $value) ?? '';

        return $value === '' ? null : $value;
    }

    public static function email(?string $value): ?string
    {
        $value = self::text($value);

        return $value === null ? null : mb_strtolower($value);
    }

    /**
     * Unicode NFC. Without this, two Malayalam strings that look identical can
     * differ byte-for-byte and break equality, search and unique constraints.
     */
    public static function normalize(string $value): string
    {
        if (class_exists(Normalizer::class) && ! Normalizer::isNormalized($value, Normalizer::FORM_C)) {
            return Normalizer::normalize($value, Normalizer::FORM_C) ?: $value;
        }

        return $value;
    }
}
