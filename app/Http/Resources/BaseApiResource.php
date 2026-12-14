<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Locale;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Every API Resource extends this. It holds the handful of behaviours that would
 * otherwise be repeated across ~15 resources: language resolution, one date
 * format, and null-safe media URLs.
 */
abstract class BaseApiResource extends JsonResource
{
    /**
     * A translatable JSON field resolved to a single string for the request locale.
     */
    protected function tr(string $field): ?string
    {
        $value = $this->resource->{$field} ?? null;

        if ($value === null) {
            return null;
        }

        return is_array($value) ? Locale::pick($value) : (string) $value;
    }

    /**
     * Raw {"ml": ..., "en": ...} on admin routes so both languages stay editable;
     * the resolved string everywhere else.
     *
     * @return array<string, string>|string|null
     */
    protected function whenAdmin(string $field): array|string|null
    {
        return $this->isAdminRequest()
            ? ($this->resource->{$field} ?? null)
            : $this->tr($field);
    }

    /**
     * One ISO-8601 format across the whole API, with its offset - India time
     * (+05:30), the app's zone. Clients must parse the offset, never slice it.
     */
    protected function date(string $field): ?string
    {
        $value = $this->resource->{$field} ?? null;

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
    }

    /**
     * First media item in a collection as a URL, or null.
     */
    protected function media(string $collection = 'default'): ?string
    {
        if (! method_exists($this->resource, 'getFirstMediaUrl')) {
            return null;
        }

        $url = $this->resource->getFirstMediaUrl($collection);

        return $url === '' ? null : $url;
    }

    /**
     * @return list<string>
     */
    protected function mediaList(string $collection = 'default'): array
    {
        if (! method_exists($this->resource, 'getMedia')) {
            return [];
        }

        return $this->resource->getMedia($collection)
            ->map(static fn ($media): string => $media->getFullUrl())
            ->all();
    }

    protected function isAdminRequest(): bool
    {
        return request()->is('api/*/admin/*');
    }
}
