<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Subjects are global, not per class - a class-6 student is served questions from
 * classes 1-6, so the same subject has to span classes. grade_subject records which
 * subjects a given class actually offers.
 */
final class Subject extends BaseModel implements HasMedia
{
    use HasActiveFlag;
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

    protected $fillable = ['code', 'name', 'icon', 'order', 'is_active'];

    /** @var list<string> */
    protected array $translatable = ['name'];

    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'is_active' => 'boolean',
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

    /** The uploaded icon's URL, or null when none has been attached. */
    public function iconUrl(): ?string
    {
        $url = $this->getFirstMediaUrl(self::ICON);

        return $url === '' ? null : $url;
    }

    /** @return BelongsToMany<Grade, $this> */
    public function grades(): BelongsToMany
    {
        return $this->belongsToMany(Grade::class)->withPivot('order');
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
