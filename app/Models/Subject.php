<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasExamCategory;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Subjects are global, not per class - a class-6 student is served questions from
 * classes 1-6, so the same subject has to span classes. grade_subject records which
 * subjects a given class actually offers.
 *
 * They are per exam category, though: each category has its own subjects, and a
 * code is unique within a category (docs/exam-tracks-plan.md).
 *
 * @property int|null $exam_category_id
 */
final class Subject extends BaseModel implements HasMedia
{
    use HasActiveFlag;
    use HasExamCategory;
    use HasOrdering;
    use InteractsWithMedia;

    /**
     * The subject's picture, shown wherever the app lists subjects.
     *
     * Separate from the `icon` column, which holds a short text mark - an emoji -
     * and predates this. Both may be set; the API sends them as two different
     * fields and the app prefers the picture, so neither has to know about the
     * other. See SubjectResource.
     */
    public const ICON = 'subject-icon';

    /** The downscaled copy the app is actually served. See registerMediaConversions. */
    public const ICON_THUMB = 'thumb';

    protected $fillable = ['exam_category_id', 'code', 'name', 'icon', 'order', 'is_active', 'in_timed_quiz'];

    /** @var list<string> */
    protected array $translatable = ['name'];

    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'is_active' => 'boolean',
            'in_timed_quiz' => 'boolean',
        ];
    }

    /**
     * One picture, replaced rather than appended - a subject has one icon or
     * none, and a second upload means "use this one instead".
     *
     * SVG is accepted alongside the raster formats: an icon is exactly the kind
     * of small flat artwork that is better as a vector, and it is the one place
     * in this app where the file is drawn at a dozen different sizes.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ICON)
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml']);
    }

    /**
     * The app is served a downscaled copy, never the upload.
     *
     * The artwork these come from is exported at around 1250px and over a
     * megabyte, and the app draws it at 36-64px. Asking an administrator to
     * resize a picture before uploading it is asking them to do something a
     * server does better and will silently get wrong once - so the cap on the
     * form is generous and this does the work.
     *
     * WebP, measured against the alternatives on a real 1.6 MB export of this
     * artwork:
     *
     *     webp @ 256px    19 KB     <- this
     *     png  @ 256px   103 KB
     *     png  @ 128px    32 KB
     *
     * It keeps the alpha channel these cut-outs need - they sit on coloured
     * cards, and a white box around one would be obvious - and it is five times
     * smaller than the PNG at the same size. `optimize()` is on but only does
     * anything where pngquant/optipng are installed, which they are not here and
     * may not be on the server; WebP does not need them.
     *
     * `nonQueued()` because this project's queue is `database`, and a conversion
     * waiting on a worker that is not running is an icon that never appears.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        /*
         * Order matters here, and not for style. `nonQueued()`, `format()` and
         * `optimize()` belong to MediaLibrary's Conversion; `fit()` is proxied
         * through to the underlying image driver and its declared return type is
         * that driver, not the Conversion. Chained the other way round the
         * Conversion methods appear to be called on an ImageDriver, which does
         * not have them - it works at runtime and fails static analysis, which
         * is the worst of both. Conversion methods first, manipulation last.
         */
        $this->addMediaConversion(self::ICON_THUMB)
            ->nonQueued()
            ->format('webp')
            ->optimize()
            ->fit(Fit::Contain, 256, 256);
    }

    /** The uploaded icon's URL, or null when none has been attached. */
    public function iconUrl(): ?string
    {
        $media = $this->getFirstMedia(self::ICON);

        if ($media === null) {
            return null;
        }

        /*
         * An SVG is already scalable and already tiny; rasterising it to a 256px
         * bitmap would be a downgrade, so it is served exactly as uploaded.
         */
        if ($media->mime_type === 'image/svg+xml') {
            return $media->getFullUrl();
        }

        // Falls back to the original if the conversion was never written - a
        // heavy icon beats no icon if the server cannot encode WebP.
        return $media->hasGeneratedConversion(self::ICON_THUMB)
            ? $media->getFullUrl(self::ICON_THUMB)
            : $media->getFullUrl();
    }

    /** @return BelongsToMany<Grade, $this> */
    public function grades(): BelongsToMany
    {
        return $this->belongsToMany(Grade::class)->withPivot('order');
    }

    /** @return HasMany<Question, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    /** @return HasMany<Topic, $this> */
    public function topics(): HasMany
    {
        return $this->hasMany(Topic::class);
    }

    /**
     * Subjects offered by any class at or below the given one - the student's
     * subject list.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeForGradeUpTo(Builder $query, int $gradeNumber): Builder
    {
        return $query->whereHas(
            'grades',
            fn (Builder $q) => $q->where('number', '<=', $gradeNumber)->where('grades.is_active', true),
        );
    }
}
