<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One optional uploaded picture - a badge or a reward has one or none, and a
 * second upload replaces the first. The app is sent a downscaled copy, never the
 * upload: it is drawn at no more than about 100 points.
 *
 * No SVG: an uploaded SVG can carry script, and this artwork does not need it.
 */
trait HasIconImage
{
    use InteractsWithMedia;

    public const ICON = 'icon-image';

    public const ICON_THUMB = 'thumb';

    /** The upload rule, shared by every form that takes this picture. */
    public const ICON_RULES = ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096'];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ICON)
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /**
     * Not queued: with no worker running, a queued copy is a picture that never
     * appears. Conversion methods first, `fit()` last (see Subject).
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion(self::ICON_THUMB)
            ->nonQueued()
            ->format('webp')
            ->optimize()
            ->fit(Fit::Contain, 384, 384);
    }

    /** The picture's address, or null when none was uploaded. */
    public function iconUrl(): ?string
    {
        $media = $this->getFirstMedia(self::ICON);

        return match (true) {
            $media === null => null,
            $media->hasGeneratedConversion(self::ICON_THUMB) => $media->getFullUrl(self::ICON_THUMB),
            default => $media->getFullUrl(),
        };
    }
}
