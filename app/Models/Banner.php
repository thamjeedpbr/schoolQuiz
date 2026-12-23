<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BannerAnimation;
use App\Enums\BannerLayout;
use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasExamCategory;
use App\Models\Concerns\HasOrdering;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * A promotional card on the student home screen.
 *
 * @property array<string, string>|null $tag
 * @property array<string, string> $title
 * @property array<string, string>|null $subtitle
 * @property array<string, string>|null $cta_label
 * @property string|null $link_url
 * @property BannerLayout $layout
 * @property BannerAnimation|null $tap_animation
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 */
final class Banner extends BaseModel implements HasMedia
{
    use HasActiveFlag;
    use HasExamCategory;
    use HasOrdering;
    use InteractsWithMedia;

    /**
     * The picture: a cut-out beside the text on a `card` banner, or the entire
     * banner on an `image` one. One collection either way - a banner has one
     * picture, and what it is FOR is what `layout` says.
     */
    public const IMAGE = 'banner';

    protected $fillable = [
        'exam_category_id',
        'tag',
        'title',
        'subtitle',
        'cta_label',
        'link_url',
        'layout',
        'tap_animation',
        'order',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    /** @var list<string> */
    protected array $translatable = ['tag', 'title', 'subtitle', 'cta_label'];

    protected function casts(): array
    {
        return [
            'layout' => BannerLayout::class,
            'tap_animation' => BannerAnimation::class,
            'order' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /**
     * One image, replaced rather than appended - a banner has one illustration or
     * none, and a second upload means "use this one instead".
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::IMAGE)
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml']);
    }

    /**
     * The whole card is one picture.
     *
     * False without one attached, however the row is set: a full-image banner
     * with no image is an empty box, and falling back to the house card at least
     * shows the heading somebody typed.
     */
    public function isFullImage(): bool
    {
        return $this->layout === BannerLayout::Image && $this->imageUrl() !== null;
    }

    public function imageUrl(): ?string
    {
        $url = $this->getFirstMediaUrl(self::IMAGE);

        return $url === '' ? null : $url;
    }

    /**
     * Active *and* inside its scheduled window - what the app is actually served.
     *
     * A null bound is an open one, so a banner with no dates runs until somebody
     * switches it off. Kept as a scope rather than filtering in PHP so an expired
     * banner never leaves the database, whatever else queries the table.
     *
     * @param  Builder<Banner>  $query
     * @return Builder<Banner>
     */
    public function scopeLive(Builder $query): Builder
    {
        $now = CarbonImmutable::now();

        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
    }

    /**
     * Whether the banner is on air right now, for the admin listing - the same
     * rule as scopeLive, answered per row.
     */
    public function isLive(): bool
    {
        $now = CarbonImmutable::now();

        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lessThanOrEqualTo($now))
            && ($this->ends_at === null || $this->ends_at->greaterThanOrEqualTo($now));
    }
}
