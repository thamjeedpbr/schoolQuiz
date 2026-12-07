<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Site-wide switches an administrator changes from the panel.
 *
 * A key with no `settings` row falls back to `config('quiz.settings.<key>')`, so
 * the default lives with every other tunable and a fresh install needs no seed.
 * Values are cached forever and dropped on every write, because they are read on
 * every answer and change perhaps once a term.
 */
final class AppSettings
{
    public const SHOW_ANSWER_EXPLANATIONS = 'show_answer_explanations';

    private const CACHE_KEY = 'app_settings';

    /** Whether students see a question's explanation after answering it. */
    public static function showAnswerExplanations(): bool
    {
        return (bool) self::get(self::SHOW_ANSWER_EXPLANATIONS);
    }

    public static function get(string $key): mixed
    {
        $stored = self::all();

        return array_key_exists($key, $stored)
            ? $stored[$key]
            : config("quiz.settings.{$key}");
    }

    public static function set(string $key, mixed $value, ?int $userId = null): void
    {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $userId],
        );

        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, mixed> */
    private static function all(): array
    {
        /** @var array<string, mixed> */
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn (): array => Setting::query()->pluck('value', 'key')->all(),
        );
    }
}
