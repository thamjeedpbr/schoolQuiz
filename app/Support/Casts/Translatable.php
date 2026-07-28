<?php

declare(strict_types=1);

namespace App\Support\Casts;

use App\Support\Sanitizer;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Casts a translatable JSON column to and from ["ml" => "...", "en" => "..."].
 *
 * The model always holds the full array - resolution to a single language happens
 * in API Resources only, never here, so admin editing keeps both languages.
 *
 * @implements CastsAttributes<array<string, string>, mixed>
 */
final class Translatable implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        if (! is_array($decoded)) {
            // Tolerate legacy/plain strings by treating them as the fallback locale.
            return [config('quiz.fallback_locale') => (string) $value];
        }

        /** @var array<string, string> */
        return array_filter(
            $decoded,
            static fn (mixed $v, string $k): bool => is_string($v) && in_array($k, config('quiz.locales'), true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = [config('quiz.fallback_locale') => $value];
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException("[{$key}] must be an array of locale => text.");
        }

        $clean = [];

        foreach (config('quiz.locales') as $locale) {
            $text = $value[$locale] ?? null;

            if (is_string($text)) {
                $text = Sanitizer::text($text);
            }

            if ($text !== null && $text !== '') {
                $clean[$locale] = $text;
            }
        }

        return $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
