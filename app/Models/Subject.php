<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use App\Models\Concerns\HasOrdering;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Subjects are global, not per class - a class-6 student is served questions from
 * classes 1-6, so the same subject has to span classes. grade_subject records which
 * subjects a given class actually offers.
 */
final class Subject extends BaseModel
{
    use HasActiveFlag;
    use HasOrdering;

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
