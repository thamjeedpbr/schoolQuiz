<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\Casts\Translatable;
use App\Support\Locale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Adds the Translatable cast to the columns listed in $translatable, plus query
 * helpers for searching and sorting inside the JSON.
 *
 *   protected array $translatable = ['name', 'body'];
 */
trait HasTranslations
{
    /**
     * Translatable JSON columns, cast to ["ml" => ..., "en" => ...].
     *
     * @var list<string>
     */
    protected array $translatable = [];

    public function initializeHasTranslations(): void
    {
        foreach ($this->translatable as $field) {
            $this->casts[$field] = Translatable::class;
        }
    }

    /** The value of a translatable field in the current request locale. */
    public function translate(string $field, ?string $locale = null): ?string
    {
        $value = $this->getAttribute($field);

        return is_array($value) ? Locale::pick($value, $locale) : $value;
    }

    /**
     * WHERE on one locale inside the JSON column.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeWhereTranslation(Builder $query, string $field, string $value, ?string $locale = null): Builder
    {
        $locale ??= Locale::current();

        return $query->where("{$field}->{$locale}", $value);
    }

    /**
     * LIKE search across every supported locale of a translatable column.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeSearchTranslation(Builder $query, string $field, string $term): Builder
    {
        return $query->where(function (Builder $q) use ($field, $term): void {
            foreach (Locale::supported() as $locale) {
                $q->orWhere("{$field}->{$locale}", 'like', "%{$term}%");
            }
        });
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function scopeOrderByTranslation(Builder $query, string $field, string $direction = 'asc', ?string $locale = null): Builder
    {
        $locale ??= Locale::current();

        return $query->orderBy("{$field}->{$locale}", $direction);
    }
}
